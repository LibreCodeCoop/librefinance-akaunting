<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceAkaunting\Listener;

use OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent;
use OCA\LibreFinanceAkaunting\Import\Source\AkauntingRestExportSource;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Declares the read-only Akaunting provider. Registration grants no access and
 * no destination write authority; core keeps every permission, gate and write.
 *
 * @template-implements IEventListener<Event>
 */
final class ImportSourceRegistrationListener implements IEventListener {
    public function handle(Event $event): void {
        if (!$event instanceof RegisterImportSourcesEvent) {
            return;
        }
        $event->register(AkauntingRestExportSource::provider());
    }
}
