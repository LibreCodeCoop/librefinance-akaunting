<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Settings;

use OCA\LibreFinanceAkaunting\AppInfo\Application;
use OCA\LibreFinanceAkaunting\Service\ConnectionSettings;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * Admin-only panel in the existing LibreFinance settings section. Nextcloud shows admin settings to
 * administrators only; the controller routes enforce the same independently. The form never receives
 * the stored password, only whether one exists.
 */
final class Admin implements ISettings {
    public const SECTION = 'librefinance';

    public function __construct(private ConnectionSettings $settings) {
    }

    public function getForm(): TemplateResponse {
        Util::addScript(Application::APP_ID, 'admin');
        $connection = $this->settings->get();
        return new TemplateResponse(Application::APP_ID, 'admin', ['connection' => $connection], '');
    }

    public function getSection(): string {
        return self::SECTION;
    }

    public function getPriority(): int {
        return 60;
    }
}
