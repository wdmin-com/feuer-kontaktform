<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Role-based permissions for the plugin, shared by the admin pages and the REST API.
 *
 * Mirrors the role matrix configured under Einstellungen → Berechtigungen.
 */
final class Feuer_Kontaktform_Support_Access
{
    public const TICKETS_VIEW = 'tickets_view';
    public const TICKETS_REPLY = 'tickets_reply';
    public const DEPARTMENTS_MANAGE = 'departments_manage';
    public const SETTINGS_MANAGE = 'settings_manage';
    public const LOGS_VIEW = 'logs_view';

    public function __construct(private Feuer_Kontaktform_Support_Ticket_Store $store)
    {
    }

    /** @return array<string,string> Permission key => German label. */
    public static function sections(): array
    {
        return [
            self::TICKETS_VIEW => 'Anfragen ansehen',
            self::TICKETS_REPLY => 'Anfragen beantworten',
            self::DEPARTMENTS_MANAGE => 'Abteilungen & Themen verwalten',
            self::SETTINGS_MANAGE => 'Einstellungen verwalten',
            self::LOGS_VIEW => 'Protokolle ansehen',
        ];
    }

    /** Roles that may see tickets (administrators always), e.g. for assignee lists. */
    public function team_roles(): array
    {
        $settings = $this->store->get_settings();
        $roles = ['administrator'];
        foreach ((is_array($settings['role_access'] ?? null) ? $settings['role_access'] : []) as $role => $permissions) {
            if (! empty($permissions[self::TICKETS_VIEW]) || ! empty($permissions[self::TICKETS_REPLY])) {
                $roles[] = (string) $role;
            }
        }
        return array_values(array_unique($roles));
    }

    public function is_admin(): bool
    {
        return current_user_can('manage_options');
    }

    public function can(string $permission): bool
    {
        if (! is_user_logged_in()) {
            return false;
        }

        if ($this->is_admin()) {
            return true;
        }

        $settings = $this->store->get_settings();
        $role_access = is_array($settings['role_access'] ?? null) ? $settings['role_access'] : [];
        $user = wp_get_current_user();

        foreach ((array) ($user->roles ?? []) as $role_key) {
            if (! empty($role_access[$role_key][$permission])) {
                return true;
            }
        }

        return false;
    }
}
