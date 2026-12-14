<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Stores e-mail attachments outside public access and streams them to
 * logged-in team members through the REST API.
 *
 * Files live in wp-content/uploads/feuer-kontaktform-mail/YYYY/MM under a
 * random name without the original extension; the folder is closed with
 * .htaccess, web.config and index.php. The original name is kept in the
 * database only.
 */
final class Feuer_Kontaktform_Support_Attachments
{
    public const DIRECTORY = 'feuer-kontaktform-mail';

    /** Extensions that are never stored, even though the folder is not web-accessible. */
    private const BLOCKED_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'pht', 'cgi', 'pl', 'py', 'sh', 'bat', 'cmd', 'com', 'exe', 'msi', 'scr', 'vbs', 'js', 'jse', 'wsf', 'jar', 'ps1', 'hta', 'htaccess', 'svgz'];

    public static function base_dir(): string
    {
        $uploads = wp_upload_dir(null, false);
        return wp_normalize_path(rtrim((string) $uploads['basedir'], '/') . '/' . self::DIRECTORY);
    }

    public static function max_bytes(): int
    {
        return (int) apply_filters('feuer_kontaktform_attachment_max_bytes', 10 * 1024 * 1024);
    }

    public static function max_per_message(): int
    {
        return (int) apply_filters('feuer_kontaktform_attachment_max_per_message', 10);
    }

    /** Whether a file name may be stored. */
    public static function is_allowed(string $file_name, int $size): bool
    {
        if ($size <= 0 || $size > self::max_bytes()) {
            return false;
        }
        $parts = explode('.', strtolower($file_name));
        array_shift($parts);
        foreach ($parts as $extension) {
            if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Writes the file and returns the path relative to base_dir(), or '' on failure.
     */
    public static function write(string $content): string
    {
        $base = self::base_dir();
        $relative = gmdate('Y/m') . '/' . bin2hex(random_bytes(16)) . '.dat';
        $absolute = $base . '/' . $relative;
        if (! wp_mkdir_p(dirname($absolute))) {
            return '';
        }
        self::protect($base);
        if (file_put_contents($absolute, $content) === false) {
            return '';
        }
        return $relative;
    }

    /** Absolute path for a stored relative path; '' if it would leave the attachment folder. */
    public static function absolute_path(string $relative): string
    {
        $base = self::base_dir();
        $path = wp_normalize_path($base . '/' . ltrim($relative, '/'));
        if ($relative === '' || str_contains($relative, '..') || ! str_starts_with($path, $base . '/')) {
            return '';
        }
        return $path;
    }

    public static function delete(string $relative): void
    {
        $path = self::absolute_path($relative);
        if ($path !== '' && is_file($path)) {
            wp_delete_file($path);
        }
    }

    private static function protect(string $base): void
    {
        $files = [
            '.htaccess' => "# Feuer-Kontaktform: E-Mail-Anhänge nur über WordPress abrufbar\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
            'index.php' => "<?php\n// Silence is golden.\n",
        ];
        foreach ($files as $name => $content) {
            if (! is_file($base . '/' . $name)) {
                file_put_contents($base . '/' . $name, $content);
            }
        }
    }

    /**
     * Sends the file to the browser and ends the request.
     *
     * @return never|WP_Error
     */
    public static function stream(array $attachment)
    {
        $path = self::absolute_path((string) ($attachment['stored_path'] ?? ''));
        if ($path === '' || ! is_readable($path)) {
            return new WP_Error('feuer_attachment_missing', 'Die Datei ist nicht mehr vorhanden.', ['status' => 404]);
        }

        $name = sanitize_file_name((string) ($attachment['file_name'] ?? 'anhang')) ?: 'anhang';
        $mime = (string) ($attachment['mime_type'] ?? '');
        $inline_types = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'];
        $disposition = in_array($mime, $inline_types, true) ? 'inline' : 'attachment';

        nocache_headers();
        header('Content-Type: ' . (in_array($mime, $inline_types, true) ? $mime : 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: ' . $disposition . '; filename="' . str_replace('"', '', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        readfile($path);
        exit;
    }
}
