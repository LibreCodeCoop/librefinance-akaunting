<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Service;

use InvalidArgumentException;
use JsonException;
use OCA\LibreFinanceAkaunting\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Stores the structured source connection in the Nextcloud app configuration as ONE sensitive,
 * revisioned record (`db_connection`: parameters, password and an opaque revision). A single write
 * makes endpoint and credential change together, so a new endpoint can never be active with an old
 * password, and a failed write leaves the previous revision active. `db_password` is a sensitive
 * mirror written BEFORE the record and never used as authority. Nothing here returns, logs or
 * exports the password except password(), used solely to open the source connection.
 */
class ConnectionSettings {
    private const RECORD = 'db_connection';
    private const PASSWORD = 'db_password';

    public function __construct(private IAppConfig $config) {
    }

    /**
     * @return ?array{host:string,port:int,database:string,username:string,prefix:string,companies:list<int>,
     *     instanceId:string,revision:string,hasPassword:bool}  Never contains the password.
     */
    public function get(): ?array {
        $record = $this->record();
        return $record === null ? null
            : $record['params'] + ['revision' => $record['revision'], 'hasPassword' => $record['password'] !== ''];
    }

    /**
     * @param array<string,mixed> $input
     * @param ?string $password Null or empty keeps the stored password only for the SAME endpoint
     *     (host, port, database and username); any other change requires a new password.
     * @throws InvalidArgumentException invalid_<field> | invalid_password
     */
    public function save(array $input, ?string $password): void {
        $valid = DatabaseConnection::validate($input);
        $replace = $password !== null && $password !== '';
        if ($replace && !DatabaseConnection::validPassword($password)) {
            throw new InvalidArgumentException('invalid_password');
        }
        if (!$replace) {
            $current = $this->record();
            if ($current === null || $current['password'] === '') {
                throw new InvalidArgumentException('invalid_password');
            }
            foreach (['host', 'port', 'database', 'username'] as $field) {
                if ($current['params'][$field] !== $valid[$field]) {
                    // Never send the stored credential to a different endpoint or account.
                    throw new InvalidArgumentException('invalid_password');
                }
            }
            $password = $current['password'];
        }
        $this->write($valid, (string)$password);
    }

    /** Removes the whole connection; the authoritative record goes first so no state is reusable. */
    public function clear(): void {
        $this->config->deleteKey(Application::APP_ID, self::RECORD);
        $this->config->deleteKey(Application::APP_ID, self::PASSWORD);
    }

    /** Removes only the credential, keeping the nonsecret parameters (new revision, no password). */
    public function clearPassword(): void {
        $record = $this->record();
        if ($record !== null) {
            $this->write($record['params'], '');
        }
        $this->config->deleteKey(Application::APP_ID, self::PASSWORD);
    }

    /**
     * Open a source operation with a single validated credential/parameter
     * revision. Never read the endpoint and password in separate calls.
     * The callback must not return or log the secret.
     */
    public function withConnection(callable $operation): mixed {
        $record = $this->record();
        if ($record === null || $record['password'] === '') {
            throw new \DomainException('not_configured');
        }
        return $operation($record['params'] + ['revision' => $record['revision']], $record['password']);
    }

    /** For opening the source connection only. */
    public function password(): string {
        $record = $this->record();
        return $record === null ? '' : $record['password'];
    }

    /** @param array<string,mixed> $params */
    private function write(array $params, string $password): void {
        $revision = bin2hex(random_bytes(8));
        if ($password !== '') {
            $this->config->setValueString(Application::APP_ID, self::PASSWORD, $password, true, true);
        }
        $this->config->setValueString(Application::APP_ID, self::RECORD,
            json_encode(['params' => $params, 'password' => $password, 'revision' => $revision], JSON_THROW_ON_ERROR),
            true, true);
    }

    /** @return ?array{params:array<string,mixed>,password:string,revision:string} */
    private function record(): ?array {
        if (!$this->config->hasKey(Application::APP_ID, self::RECORD, true)) {
            return null;
        }
        try {
            $data = json_decode($this->config->getValueString(Application::APP_ID, self::RECORD, '', true),
                true, 6, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !is_string($data['password'] ?? null) || !is_string($data['revision'] ?? null)
                || preg_match('/^[a-f0-9]{16}$/D', $data['revision']) !== 1) {
                return null;
            }
            return ['params' => DatabaseConnection::validate((array)($data['params'] ?? [])),
                'password' => $data['password'], 'revision' => $data['revision']];
        } catch (JsonException | InvalidArgumentException) {
            return null;
        }
    }
}
