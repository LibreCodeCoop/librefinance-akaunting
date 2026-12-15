<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Command;

use DomainException;
use OCA\LibreFinance\PublicAPI\StagedMigrationApi;
use OCA\LibreFinanceAkaunting\Import\Database\AkauntingDatabaseExtractor;
use OCA\LibreFinanceAkaunting\Service\AkauntingStagedCaptureService;
use OCA\LibreFinanceAkaunting\Service\ConnectionSettings;
use OCA\LibreFinanceAkaunting\Service\DatabaseConnection;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Server-side operator path for large imports, outside the HTTP request timeout.
 * The OS operator explicitly selects an enabled Nextcloud actor. Core still
 * enforces workspace capabilities and capture ownership on every call. Only
 * a system-admin actor may use the configured database credential.
 */
final class StageMigration extends Command {
    public function __construct(
        private ConnectionSettings $settings,
        private IConfig $config,
        private IUserManager $users,
        private IUserSession $session,
        private IGroupManager $groups,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:akaunting:stage')
            ->setDescription('Capture and apply a verified Akaunting migration incrementally')
            ->addArgument('action', InputArgument::REQUIRED,
                'capture, status, verify, evidence, bind, retain, review, plan, apply or discard')
            ->addArgument('actor', InputArgument::REQUIRED, 'Enabled Nextcloud actor ID')
            ->addArgument('space', InputArgument::REQUIRED, 'Authorized destination workspace ID')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Configured source company ID')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Reviewed connection revision')
            ->addOption('capture', null, InputOption::VALUE_REQUIRED, 'Opaque capture ID')
            ->addOption('resource', null, InputOption::VALUE_REQUIRED, 'Resource to map')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Previous review continuation', '0')
            ->addOption('evidence', null, InputOption::VALUE_REQUIRED, 'Exact source binding evidence digest')
            ->addOption('chain', null, InputOption::VALUE_REQUIRED, 'Exact verified capture chain digest for retention')
            ->addOption('binding-revision', null, InputOption::VALUE_REQUIRED, 'Expected source binding revision', '0')
            ->addOption('mapping', null, InputOption::VALUE_REQUIRED, 'Exact mapping hash from review')
            ->addOption('plan', null, InputOption::VALUE_REQUIRED, 'Exact native plan hash')
            ->addOption('confirmed', null, InputOption::VALUE_NONE, 'Explicit confirmation of reviewed binding, retention or plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $previous = $this->session->getUser();
        try {
            $actorId = (string)$input->getArgument('actor');
            $actor = $this->users->get($actorId);
            if ($actor === null || !$actor->isEnabled()) throw new DomainException('invalid_migration_actor');
            $space = self::integer($input->getArgument('space'), 1);
            $this->session->setUser($actor);
            $action = (string)$input->getArgument('action');
            $id = (string)$input->getOption('capture');
            $resource = (string)$input->getOption('resource');
            $after = self::integer($input->getOption('after'), 0);
            $mapping = (string)$input->getOption('mapping');
            $confirmed = (bool)$input->getOption('confirmed');
            if (!class_exists(StagedMigrationApi::class)) throw new DomainException('staged_migration_unavailable');
            $migration = Server::get(StagedMigrationApi::class);
            $result = match ($action) {
                'capture' => $this->capture($input, $actorId, $space, $migration),
                'status' => $migration->status($space, $id),
                'verify' => $migration->verifyNext($space, $id),
                'evidence' => $migration->bindingEvidence($space, $id),
                'bind' => $confirmed
                    ? $migration->confirmBinding($space, $id, (string)$input->getOption('evidence'),
                        self::integer($input->getOption('binding-revision'), 0))
                    : throw new DomainException('import_confirmation_required'),
                'retain' => $migration->retain($space, $id, (string)$input->getOption('chain'), $confirmed),
                'review' => $migration->review($space, $id, $resource, $after),
                'plan' => $migration->plan($space, $id, $resource, $after, $mapping),
                'apply' => $migration->apply($space, $id, $resource, $after, $mapping,
                    (string)$input->getOption('plan'), $confirmed),
                'discard' => $confirmed ? $migration->discardNext($space, $id)
                    : throw new DomainException('import_confirmation_required'),
                default => throw new DomainException('invalid_migration_action'),
            };
            // Raw prevents console markup in diagnostics from changing output.
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (DomainException $e) {
            // Stable machine-readable codes only, never driver values or secrets.
            $code = explode(':', $e->getMessage(), 2)[0];
            $output->writeln(json_encode(['error' => preg_match('/^[a-z_]{1,64}$/D', $code) === 1
                ? $code : 'migration_failed'], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        } catch (\Throwable) {
            $output->writeln('{"error":"migration_failed"}', OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        } finally {
            $this->session->setUser($previous);
        }
    }

    private function capture(InputInterface $input, string $actorId, int $space, StagedMigrationApi $migration): array {
        if (!$this->groups->isAdmin($actorId)) throw new DomainException('permission_denied');
        $migration->requireCaptureAccess($space);
        $company = self::integer($input->getOption('company'), 1);
        $revision = (string)$input->getOption('revision');
        return $this->settings->withConnection(function (array $settings, string $password) use ($company, $space, $revision): array {
            if ($revision === '' || !hash_equals($settings['revision'], $revision)) {
                throw new DomainException('revision_mismatch');
            }
            if (!in_array($company, $settings['companies'], true)) {
                throw new DomainException('database_company_scope_invalid');
            }
            $ca = $this->config->getSystemValueString('librefinance_akaunting_db_ca_file', '');
            $pdo = DatabaseConnection::open($settings, $password, $ca === '' ? null : $ca);
            return Server::get(AkauntingStagedCaptureService::class)->capture(new AkauntingDatabaseExtractor($pdo, $settings['prefix']),
                $settings['instanceId'], [$company => $space], $settings['evidence'] ?? []);
        });
    }

    private static function integer(mixed $value, int $min): int {
        if (!is_int($value) && (!is_string($value) || preg_match('/^(0|[1-9][0-9]*)$/D', $value) !== 1)) {
            throw new DomainException('invalid_migration_scope');
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]);
        if ($integer === false) throw new DomainException('invalid_migration_scope');
        return $integer;
    }
}
