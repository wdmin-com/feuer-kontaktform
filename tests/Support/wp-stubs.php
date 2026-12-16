<?php
/**
 * Minimal stand-ins for the WordPress functions and classes the tested code calls.
 * Test state lives in $GLOBALS['feuer_test'].
 */

declare(strict_types=1);

$GLOBALS['feuer_test'] = [];

function feuer_test_reset(): void
{
    $GLOBALS['feuer_test'] = [
        'logged_in' => true,
        'user_id' => 7,
        'roles' => ['editor'],
        'caps' => [],
        'routes' => [],
        'actions' => [],
        'users' => [(object) ['ID' => 7, 'display_name' => 'Erika Muster'], (object) ['ID' => 8, 'display_name' => 'Max Wehr']],
    ];
}
feuer_test_reset();

function add_action(string $hook, $callback): void
{
    $GLOBALS['feuer_test']['actions'][$hook][] = $callback;
}

function register_rest_route(string $namespace, string $route, array $args): void
{
    $GLOBALS['feuer_test']['routes'][$namespace . $route] = $args;
}

function is_user_logged_in(): bool
{
    return (bool) $GLOBALS['feuer_test']['logged_in'];
}

function current_user_can(string $cap): bool
{
    return in_array($cap, $GLOBALS['feuer_test']['caps'], true);
}

function get_current_user_id(): int
{
    return $GLOBALS['feuer_test']['logged_in'] ? (int) $GLOBALS['feuer_test']['user_id'] : 0;
}

function wp_get_current_user(): object
{
    return (object) [
        'ID' => get_current_user_id(),
        'roles' => $GLOBALS['feuer_test']['roles'],
        'display_name' => 'Erika Muster',
        'user_login' => 'erika',
        'user_email' => 'erika@example.org',
    ];
}

function get_users(array $args = []): array
{
    return $GLOBALS['feuer_test']['users'];
}

function absint($value): int
{
    return abs((int) $value);
}

function sanitize_textarea_field(string $value): string
{
    return trim(strip_tags($value));
}

function wp_timezone(): DateTimeZone
{
    return new DateTimeZone('Europe/Berlin');
}

function sanitize_text_field($value): string
{
    return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $value)));
}

function sanitize_key($value): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
}

function sanitize_email($value): string
{
    return filter_var(trim((string) $value), FILTER_VALIDATE_EMAIL) ?: '';
}

function wp_json_encode($value)
{
    return json_encode($value);
}

function current_time(string $type)
{
    return $GLOBALS['feuer_test']['now'] ?? '2026-12-03 12:00:00';
}

function get_option(string $name, $default = false)
{
    return $GLOBALS['feuer_test']['options'][$name] ?? $default;
}

function update_option(string $name, $value, $autoload = null): bool
{
    $GLOBALS['feuer_test']['options'][$name] = $value;
    return true;
}

function delete_option(string $name): bool
{
    unset($GLOBALS['feuer_test']['options'][$name]);
    return true;
}

function get_transient(string $name)
{
    return $GLOBALS['feuer_test']['transients'][$name] ?? false;
}

function set_transient(string $name, $value, int $ttl = 0): bool
{
    $GLOBALS['feuer_test']['transients'][$name] = $value;
    return true;
}

function delete_transient(string $name): bool
{
    unset($GLOBALS['feuer_test']['transients'][$name]);
    return true;
}

function do_action(string $hook, ...$args): void
{
    $GLOBALS['feuer_test']['fired'][] = [$hook, $args];
}

function apply_filters(string $hook, $value, ...$args)
{
    $filter = $GLOBALS['feuer_test']['filters'][$hook] ?? null;
    return $filter ? $filter($value, ...$args) : $value;
}

function get_bloginfo(string $show = ''): string
{
    return 'Feuerwehr Musterstadt';
}

function rest_url(string $path = ''): string
{
    return 'https://example.org/wp-json/' . ltrim($path, '/');
}

function wp_create_nonce($action = -1): string
{
    return 'nonce123';
}

function add_query_arg(string $key, string $value, string $url): string
{
    return $url . (str_contains($url, '?') ? '&' : '?') . rawurlencode($key) . '=' . rawurlencode($value);
}

function home_url(string $path = ''): string
{
    return 'https://example.org/' . ltrim($path, '/');
}

function wp_salt(string $scheme = 'auth'): string
{
    return 'test-salt-' . $scheme;
}

class WP_Error
{
    public function __construct(public string $code = '', public string $message = '', public array $data = [])
    {
    }

    public function get_error_code(): string
    {
        return $this->code;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }

    public function get_error_data(): array
    {
        return $this->data;
    }
}

class WP_REST_Response
{
    public array $headers = [];

    public function __construct(public $data = null, public int $status = 200)
    {
    }

    public function header(string $key, string $value): void
    {
        $this->headers[$key] = $value;
    }

    public function get_data()
    {
        return $this->data;
    }

    public function set_data($data): void
    {
        $this->data = $data;
    }
}

class WP_REST_Request implements ArrayAccess
{
    public function __construct(private array $params = [])
    {
    }

    public function offsetExists($offset): bool
    {
        return array_key_exists($offset, $this->params);
    }

    public function offsetGet($offset): mixed
    {
        return $this->params[$offset] ?? null;
    }

    public function offsetSet($offset, $value): void
    {
        $this->params[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->params[$offset]);
    }
}

if (! defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);
}

function admin_url(string $path = ''): string
{
    return 'https://example.org/wp-admin/' . ltrim($path, '/');
}

function get_permalink($post = 0)
{
    return $GLOBALS['feuer_test']['permalinks'][(int) $post] ?? false;
}

function wp_parse_url(string $url, int $component = -1)
{
    return parse_url($url, $component);
}

function get_user_meta(int $user_id, string $key, bool $single = false)
{
    return $GLOBALS['feuer_test']['user_meta'][$user_id][$key] ?? '';
}

function update_user_meta(int $user_id, string $key, $value): bool
{
    $GLOBALS['feuer_test']['user_meta'][$user_id][$key] = $value;
    return true;
}

function esc_url_raw(string $url): string
{
    return $url;
}

function esc_html($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}

function esc_attr($text): string
{
    return esc_html($text);
}

function esc_textarea($text): string
{
    return esc_html($text);
}

function esc_url(string $url): string
{
    return esc_html($url);
}

function wp_date(string $format, ?int $timestamp = null): string
{
    return (new DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone(wp_timezone())->format($format);
}

function wp_login_url(string $redirect = ''): string
{
    return 'https://example.org/wp-login.php?redirect_to=' . rawurlencode($redirect);
}

function get_userdata(int $user_id)
{
    return (object) ['ID' => $user_id, 'display_name' => 'Benutzer ' . $user_id];
}
