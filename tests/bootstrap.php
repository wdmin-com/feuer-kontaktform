<?php
/**
 * Unit-test bootstrap: loads the plugin classes against a tiny WordPress stub layer,
 * so tests run without a database or a WordPress install.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

require __DIR__ . '/Support/wp-stubs.php';

$root = dirname(__DIR__);
require $root . '/includes/support/interface-feuer-kontaktform-support-ticket-store.php';
require $root . '/includes/support/class-feuer-kontaktform-support-desk-settings.php';
require $root . '/includes/support/class-feuer-kontaktform-support-access.php';
require $root . '/includes/support/class-feuer-kontaktform-support-ticket-service.php';
require $root . '/includes/support/class-feuer-kontaktform-support-blocklist.php';
require $root . '/includes/support/class-feuer-kontaktform-support-rest.php';
require $root . '/includes/support/class-feuer-kontaktform-support-mime-message.php';
require $root . '/includes/support/class-feuer-kontaktform-support-imap-client.php';
require $root . '/includes/support/class-feuer-kontaktform-support-attachments.php';
require $root . '/includes/support/class-feuer-kontaktform-support-web-push.php';
require $root . '/includes/support/class-feuer-kontaktform-support-signal.php';
require $root . '/includes/support/class-feuer-kontaktform-support-share-page.php';
require $root . '/includes/support/class-feuer-kontaktform-support-desk-page.php';
require $root . '/includes/support/class-feuer-kontaktform-support-notifications.php';
require $root . '/includes/support/class-feuer-kontaktform-support-automation.php';
require $root . '/includes/support/class-feuer-kontaktform-support-status-page.php';
require $root . '/includes/support/class-feuer-kontaktform-support-reports.php';
require $root . '/includes/support/class-feuer-kontaktform-support-rest-desk.php';
require $root . '/includes/support/class-feuer-kontaktform-support-routing.php';
require $root . '/includes/support/class-feuer-kontaktform-support-rest-routing.php';
require $root . '/includes/support/trait-feuer-kontaktform-support-desk-queries.php';
require $root . '/includes/support/class-feuer-kontaktform-support-db.php';
require $root . '/includes/support/class-feuer-kontaktform-support-frontend.php';

require __DIR__ . '/Support/InMemoryStore.php';
