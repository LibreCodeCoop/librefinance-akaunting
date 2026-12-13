<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Controller;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinanceAkaunting\AppInfo\Application;
use OCA\LibreFinanceAkaunting\Import\Database\AkauntingDatabaseExtractor;
use OCA\LibreFinanceAkaunting\Import\Interchange\AkauntingDatabaseBundleConverter;
use OCA\LibreFinanceAkaunting\Service\ConnectionSettings;
use OCA\LibreFinanceAkaunting\Service\DatabaseConnection;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use PDO;
use Throwable;

/**
 * Administrator-only connection management and export of the direct MySQL source.
 *
 * Authorization: none of these methods carries #[NoAdminRequired], so Nextcloud's security middleware
 * allows administrators only; none carries #[NoCSRFRequired], so every request needs the request token.
 * Responses are built from stable error codes only: neither exception messages nor the password (nor any
 * submitted value) is ever echoed or logged. The export performs no destination write: it only returns
 * the neutral bundle for the operator to supply to core's existing review UI.
 */
class ConnectionController extends Controller {
    public function __construct(IRequest $request, private ConnectionSettings $settings,
        private IConfig $systemConfig) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[FrontpageRoute(verb: 'GET', url: '/connection')]
    public function show(): JSONResponse {
        return new JSONResponse(['connection' => $this->settings->get()]);
    }

    /** @param list<string> $companies */
    #[FrontpageRoute(verb: 'POST', url: '/connection')]
    public function save(string $host = '', string $port = '', string $database = '', string $username = '',
        string $password = '', string $prefix = '', array $companies = [], string $instanceId = '',
        array $evidence = []): JSONResponse {
        try {
            $this->settings->save(['host' => $host, 'port' => $port, 'database' => $database,
                'username' => $username, 'prefix' => $prefix, 'companies' => array_values($companies),
                'instanceId' => $instanceId, 'evidence' => array_values($evidence)],
                $password === '' ? null : $password);
        } catch (InvalidArgumentException $e) {
            return $this->error($e, Http::STATUS_BAD_REQUEST);
        } catch (Throwable) {
            return $this->failure();
        }
        return new JSONResponse(['connection' => $this->settings->get()]);
    }

    /** `scope` is `password` (credential only) or `all` (every stored connection value). */
    #[FrontpageRoute(verb: 'POST', url: '/connection/remove')]
    public function remove(string $scope = 'password'): JSONResponse {
        if (!in_array($scope, ['password', 'all'], true)) {
            return new JSONResponse(['error' => 'invalid_scope'], Http::STATUS_BAD_REQUEST);
        }
        $scope === 'all' ? $this->settings->clear() : $this->settings->clearPassword();
        return new JSONResponse(['connection' => $this->settings->get()]);
    }

    #[FrontpageRoute(verb: 'POST', url: '/connection/test')]
    public function test(): JSONResponse {
        return $this->guarded(function (array $config, string $password): JSONResponse {
            $result = (new AkauntingDatabaseExtractor($this->open($config, $password), $config['prefix']))->test();
            return new JSONResponse(['ok' => $result['ok'], 'problems' => $result['problems']]);
        });
    }

    /** Lists the source's company identities (no names or domains) so the administrator can authorize a scope. */
    #[FrontpageRoute(verb: 'POST', url: '/connection/companies')]
    public function companies(): JSONResponse {
        return $this->guarded(function (array $config, string $password): JSONResponse {
            return new JSONResponse(['companies' => (new AkauntingDatabaseExtractor(
                $this->open($config, $password), $config['prefix']))->companies()]);
        });
    }

    /** Read-only source inventory, including sources larger than one legacy bundle. No row values are returned. */
    #[FrontpageRoute(verb: 'POST', url: '/connection/inventory')]
    public function inventory(): JSONResponse {
        return $this->guarded(function (array $config, string $password): JSONResponse {
            $inventory = (new AkauntingDatabaseExtractor($this->open($config, $password), $config['prefix']))
                ->inventory($config['companies']);
            return new JSONResponse(['inventory' => $inventory]);
        });
    }

    /** Reads the authorized companies and reports what a bundle would contain, without returning record content. */
    #[FrontpageRoute(verb: 'POST', url: '/connection/preview')]
    public function preview(): JSONResponse {
        return $this->guarded(function (array $config, string $password): JSONResponse {
            $result = $this->build($config, $password);
            return new JSONResponse(['revision' => $config['revision'], 'report' => $result['report'],
                'inspection' => ['status' => $result['inspection']['status'],
                    'observedRecords' => $result['inspection']['observedRecords'],
                    'sourceAttested' => $result['inspection']['sourceAttested'],
                    'applyAuthorized' => $result['inspection']['applyAuthorized'],
                    'mappingRequired' => $result['inspection']['mappingRequired']]]);
        });
    }

    /** Downloadable neutral bundle ({manifest, chunks, artifacts}) for core's existing import review. */
    #[FrontpageRoute(verb: 'POST', url: '/connection/export')]
    public function export(string $revision = ''): DataDownloadResponse|JSONResponse {
        return $this->guarded(function (array $config, string $password) use ($revision): DataDownloadResponse|JSONResponse {
            // Export only the connection revision the administrator reviewed in the preview.
            if ($revision === '' || !hash_equals((string)$config['revision'], $revision)) {
                return new JSONResponse(['error' => 'revision_mismatch'], Http::STATUS_CONFLICT);
            }
            $result = $this->build($config, $password);
            return new DataDownloadResponse(AkauntingDatabaseBundleConverter::envelope($result),
                'akaunting-neutral-bundle.json', 'application/json');
        });
    }

    /** Test seam: the real implementation opens the validated bounded PDO session. */
    protected function open(array $config, string $password): PDO {
        $ca = $this->systemConfig->getSystemValueString('librefinance_akaunting_db_ca_file', '');
        return DatabaseConnection::open($config, $password, $ca === '' ? null : $ca);
    }

    /** @return array<string,mixed> */
    private function build(array $config, string $password): array {
        $extraction = (new AkauntingDatabaseExtractor($this->open($config, $password), $config['prefix']))
            ->extract($config['companies']);
        return (new AkauntingDatabaseBundleConverter())->convert($extraction, $config['instanceId'], $config['evidence'] ?? []);
    }

    /** @param callable(array<string,mixed>,string):(JSONResponse|DataDownloadResponse) $action
     *  Returned DomainException codes (e.g. source_tls_unavailable) are stable and value-free. */
    private function guarded(callable $action): JSONResponse|DataDownloadResponse {
        $config = $this->settings->get();
        $password = $this->settings->password();
        if ($config === null || $password === '') {
            return new JSONResponse(['error' => 'not_configured'], Http::STATUS_CONFLICT);
        }
        try {
            return $action($config, $password);
        } catch (DomainException $e) {
            return $this->error($e, Http::STATUS_UNPROCESSABLE_ENTITY);
        } catch (Throwable) {
            return $this->failure();
        }
    }

    private function error(Throwable $e, int $status): JSONResponse {
        // Messages are stable codes, optionally followed by `:<table.column names>`; anything else is hidden.
        [$code, $detail] = array_pad(explode(':', $e->getMessage(), 2), 2, '');
        if (preg_match('/^[a-z_]{1,64}$/D', $code) !== 1) {
            return $this->failure();
        }
        $body = ['error' => $code];
        if ($code === 'database_schema_mismatch' && preg_match('/^[A-Za-z0-9_.:,]{1,2000}$/D', $detail) === 1) {
            $body['problems'] = explode(',', $detail);
        }
        return new JSONResponse($body, $status);
    }

    private function failure(): JSONResponse {
        return new JSONResponse(['error' => 'internal_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
    }
}
