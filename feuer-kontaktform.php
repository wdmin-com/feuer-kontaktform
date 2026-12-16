<?php
/**
 * Plugin Name: Feuer-Kontaktform
 * Plugin URI: https://wdmin.com/
  * Description: Support- und Anfrageformular für Freiwillige Feuerwehren mit Abteilungen, Themen, Datenschutz, AJAX-Wizard, Protokollen und Entwickler-Updates.
 * Version: 3.12.0
  * Author: Walter Färber
 * Author URI: https://wdmin.com/
 * Requires at least: 7.1
 * Requires PHP: 8.1
 * License: Proprietary - personal permission required
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('FEUER_KONTAKTFORM_VERSION', '3.12.0');
define('FEUER_KONTAKTFORM_FILE', __FILE__);
define('FEUER_KONTAKTFORM_PATH', plugin_dir_path(__FILE__));
define('FEUER_KONTAKTFORM_URL', plugin_dir_url(__FILE__));

require_once FEUER_KONTAKTFORM_PATH . 'includes/class-feuer-kontaktform-updater.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/interface-feuer-kontaktform-support-ticket-store.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-desk-settings.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/trait-feuer-kontaktform-support-desk-queries.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-db.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-access.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-ticket-service.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-blocklist.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-mailer.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-mime-message.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-imap-client.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-attachments.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-inbound.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-telegram.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-web-push.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-signal.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-notifications.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-automation.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-status-page.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-reports.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-admin.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-frontend.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-rest.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-rest-desk.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-routing.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-rest-routing.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-share-page.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-desk-page.php';
require_once FEUER_KONTAKTFORM_PATH . 'includes/support/class-feuer-kontaktform-support-plugin.php';

register_activation_hook(__FILE__, ['Feuer_Kontaktform_Support_Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['Feuer_Kontaktform_Support_Plugin', 'deactivate']);

function feuer_kontaktform_plugin(): Feuer_Kontaktform_Support_Plugin
{
    static $plugin = null;

    if (! $plugin instanceof Feuer_Kontaktform_Support_Plugin) {
        $db      = new Feuer_Kontaktform_Support_DB();
        $mailer  = new Feuer_Kontaktform_Support_Mailer($db);
        $plugin  = new Feuer_Kontaktform_Support_Plugin($db, $mailer);
    }

    return $plugin;
}

feuer_kontaktform_plugin();

