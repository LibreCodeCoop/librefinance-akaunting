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
 * Stores the structured source connection in the Nextcloud app configuration. Only the password is
 * written as a sensitive value. Nothing here returns, logs or exports the password except password(),
 * which is used solely to open the source connection.
 */
class ConnectionSettings {
    private const KEYS = ['host' => 'db_host', 'port' => 'db_port', 'database' => 'db_name',
        'username' => 'db_user', 'prefix' => 'db_prefix', 'companies' => 'db_companies',
        'instanceId' => 'db_instance_id'];
    private const PASSWORD = 'db_password';

    public function __construct(private IAppConfig $config) {
    }

    /**
     * @return ?array{host:string,port:int,database:string,username:string,prefix:string,companies:list<int>,
     *     instanceId:string,hasPassword:bool}  Never contains the password.
     */
    public function get(): ?array {
        if (!$this->config->hasKey(Application::APP_ID, self::KEYS['host'], true)) {
            return null;
        }
        $raw = [];
        foreach (self::KEYS as $field => $key) {
            $raw[$field] = $this->config->getValueString(Application::APP_ID, $key, '', true);
        }
        try {
            $raw['companies'] = json_decode($raw['companies'], true, 4, JSON_THROW_ON_ERROR);
            return DatabaseConnection::validate($raw) + ['hasPassword' => $this->password() !== ''];
        } catch (JsonException | InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $input
     * @param ?string $password Null or empty keeps the stored password; a first save requires one.
     * @throws InvalidArgumentException invalid_<field> | invalid_password
     */
    public function save(array $input, ?string $password): void {
        $valid = DatabaseConnection::validate($input);
        $replace = $password !== null && $password !== '';
        if ($replace && !DatabaseConnection::validPassword($password)) {
            throw new InvalidArgumentException('invalid_password');
        }
        if (!$replace && $this->password() === '') {
            throw new InvalidArgumentException('invalid_password');
        }
        foreach (self::KEYS as $field => $key) {
            $value = $field === 'companies' ? json_encode($valid['companies'], JSON_THROW_ON_ERROR) : (string)$valid[$field];
            $this->config->setValueString(Application::APP_ID, $key, $value, true);
        }
        if ($replace) {
            $this->config->setValueString(Application::APP_ID, self::PASSWORD, $password, true, true);
        }
    }

    /** Removes the stored password and the whole connection. */
    public function clear(): void {
        foreach (array_merge(array_values(self::KEYS), [self::PASSWORD]) as $key) {
            $this->config->deleteKey(Application::APP_ID, $key);
        }
    }

    /** Removes only the credential, keeping the nonsecret parameters. */
    public function clearPassword(): void {
        $this->config->deleteKey(Application::APP_ID, self::PASSWORD);
    }

    /** For opening the source connection only. */
    public function password(): string {
        return $this->config->getValueString(Application::APP_ID, self::PASSWORD, '', true);
    }
}
