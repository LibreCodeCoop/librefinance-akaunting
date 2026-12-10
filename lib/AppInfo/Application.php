<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\AppInfo;

use OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent;
use OCA\LibreFinanceAkaunting\Listener\ImportSourceRegistrationListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Bootstrap\IBootContext;

final class Application extends App implements IBootstrap {
    public const APP_ID = 'librefinance_akaunting';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerEventListener(RegisterImportSourcesEvent::class, ImportSourceRegistrationListener::class);
    }

    public function boot(IBootContext $context): void {
    }
}
