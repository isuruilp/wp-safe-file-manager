<?php
/**
 * Plugin Name: SiteShield Safe File Manager
 * Description: A lightweight WordPress-admin file manager restricted to wp-content. No public files.php login page or external CDN dependencies.
 * Version: 1.0.0
 * Author: SiteShield
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

final class SiteShield_Safe_File_Manager
{
    private const PAGE_SLUG = 'siteshield-safe-file-manager';
    private const ACTION_NAME = 'wlsfm_action';
    private const DOWNLOAD_ACTION = 'wlsfm_download';
    private const ZIP_ACTION = 'wlsfm_zip';
    private const MAX_EDIT_BYTES = 2097152;

    private const BLOCKED_EXTENSIONS = [
        'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht',
        'phar', 'phps', 'cgi', 'pl', 'py', 'pyc', 'sh', 'bash', 'zsh', 'fish', 'exe',
        'dll', 'so', 'dylib', 'com', 'bat', 'cmd', 'msi', 'scr', 'jar', 'war', 'htaccess',
        'user.ini'
    ];

    private const EDITABLE_EXTENSIONS = [
        'txt', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'json', 'xml', 'html', 'htm',
        'md', 'markdown', 'yml', 'yaml', 'ini', 'conf', 'log', 'csv', 'svg', 'webmanifest'
    ];

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'register_menu']);
        add_action('admin_post_' . self::ACTION_NAME, [self::class, 'handle_action']);
        add_action('admin_post_' . self::DOWNLOAD_ACTION, [self::class, 'handle_download']);
        add_action('admin_post_' . self::ZIP_ACTION, [self::class, 'handle_zip_download']);
    }

    public static function register_menu(): void
    {
        add_management_page(
            'SiteShield File Manager',
            'File Manager',
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render_page']
        );
    }

    private static function require_access(): void
    {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            wp_die('You do not have permission to access this file manager.', 'Access denied', ['response' => 403]);
        }
    }

    private static function root_path(): string
    {
        $root = realpath(WP_CONTENT_DIR);
        if ($root === false || !is_dir($root)) {
            wp_die('The WordPress wp-content directory could not be found.');
        }

        return rtrim(str_replace('\\', '/', $root), '/');
    }

    private static function normalize_relative_path(string $path)
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');

        if ($path === '') {
            return '';
        }

        $parts = explode('/', $path);
        $clean = [];

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..' || strpos($part, "\0") !== false) {
                return new WP_Error('invalid_path', 'Invalid path.');
            }

            $clean[] = $part;
        }

        return implode('/', $clean);
    }

    private static function is_inside_root(string $absolute_path): bool
    {
        $root = self::root_path();
        $path = rtrim(str_replace('\\', '/', $absolute_path), '/');

        return $path === $root || strpos($path . '/', $root . '/') === 0;
    }

    private static function resolve_existing(string $relative_path)
    {
        $relative = self::normalize_relative_path($relative_path);
        if (is_wp_error($relative)) {
            return $relative;
        }

        $candidate = self::root_path() . ($relative !== '' ? '/' . $relative : '');
        $real = realpath($candidate);

        if ($real === false) {
            return new WP_Error('not_found', 'The requested file or folder was not found.');
        }

        $real = str_replace('\\', '/', $real);
        if (!self::is_inside_root($real)) {
            return new WP_Error('outside_root', 'Access outside wp-content is not allowed.');
        }

        return $real;
    }

    private static function resolve_new_item(string $parent_relative, string $name)
    {
        $parent = self::resolve_existing($parent_relative);
        if (is_wp_error($parent)) {
            return $parent;
        }

        if (!is_dir($parent)) {
            return new WP_Error('invalid_parent', 'The destination folder is invalid.');
        }

        if (!self::valid_item_name($name)) {
            return new WP_Error('invalid_name', 'The file or folder name is invalid.');
        }

        $candidate = rtrim(str_replace('\\', '/', $parent), '/') . '/' . $name;
        if (!self::is_inside_root($candidate)) {
            return new WP_Error('outside_root', 'Access outside wp-content is not allowed.');
        }

        return $candidate;
    }

    private static function valid_item_name(string $name): bool
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            return false;
        }

        if (basename($name) !== $name) {
            return false;
        }

        return !preg_match('/[\\x00-\\x1F\\x7F\\/\\\\]/u', $name);
    }

    private static function extension(string $name): string
    {
        return strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    }

    private static function blocked_extension(string $name): bool
    {
        $lower = strtolower($name);
        $extension = self::extension($lower);

        if ($lower === '.htaccess' || $lower === '.user.ini') {
            return true;
        }

        return in_array($extension, self::BLOCKED_EXTENSIONS, true);
    }

    private static function editable_file(string $path): bool
    {
        return is_file($path)
            && !self::blocked_extension(basename($path))
            && in_array(self::extension($path), self::EDITABLE_EXTENSIONS, true)
            && filesize($path) <= self::MAX_EDIT_BYTES;
    }

    private static function relative_from_root(string $absolute): string
    {
        $root = self::root_path();
        $absolute = str_replace('\\', '/', $absolute);

        if ($absolute === $root) {
            return '';
        }

        return ltrim(substr($absolute, strlen($root)), '/');
    }

    private static function current_relative_path(): string
    {
        $raw = isset($_GET['path']) ? (string) wp_unslash($_GET['path']) : '';
        $path = self::normalize_relative_path($raw);
        return is_wp_error($path) ? '' : $path;
    }

    private static function page_url(string $path = '', array $extra = []): string
    {
        $args = array_merge([
            'page' => self::PAGE_SLUG,
            'path' => $path,
        ], $extra);

        return add_query_arg($args, admin_url('tools.php'));
    }

    private static function redirect_with_notice(string $path, string $message, string $type = 'success'): void
    {
        $url = self::page_url($path, [
            'wlsfm_notice' => rawurlencode($message),
            'wlsfm_type' => $type,
        ]);

        wp_safe_redirect($url);
        exit;
    }

    private static function fail_and_redirect(string $path, $error): void
    {
        $message = is_wp_error($error) ? $error->get_error_message() : (string) $error;
        self::redirect_with_notice($path, $message, 'error');
    }

    public static function handle_action(): void
    {
        self::require_access();
        check_admin_referer(self::ACTION_NAME);

        $operation = isset($_POST['operation']) ? sanitize_key((string) wp_unslash($_POST['operation'])) : '';
        $current = isset($_POST['path']) ? (string) wp_unslash($_POST['path']) : '';
        $current = self::normalize_relative_path($current);
        if (is_wp_error($current)) {
            $current = '';
        }

        switch ($operation) {
            case 'create_folder':
                self::create_folder($current);
                break;
            case 'create_file':
                self::create_file($current);
                break;
            case 'upload':
                self::upload_files($current);
                break;
            case 'save_file':
                self::save_file($current);
                break;
            case 'rename':
                self::rename_item($current);
                break;
            case 'delete':
                self::delete_item($current);
                break;
            default:
                self::fail_and_redirect($current, 'Unknown file-manager action.');
        }
    }

    private static function create_folder(string $current): void
    {
        $name = isset($_POST['name']) ? (string) wp_unslash($_POST['name']) : '';
        $target = self::resolve_new_item($current, $name);
        if (is_wp_error($target)) {
            self::fail_and_redirect($current, $target);
        }

        if (file_exists($target)) {
            self::fail_and_redirect($current, 'A file or folder with that name already exists.');
        }

        if (!wp_mkdir_p($target)) {
            self::fail_and_redirect($current, 'The folder could not be created. Check server permissions.');
        }

        @chmod($target, 0755);
        self::redirect_with_notice($current, 'Folder created successfully.');
    }

    private static function create_file(string $current): void
    {
        $name = isset($_POST['name']) ? (string) wp_unslash($_POST['name']) : '';
        $target = self::resolve_new_item($current, $name);
        if (is_wp_error($target)) {
            self::fail_and_redirect($current, $target);
        }

        if (self::blocked_extension($name) || !in_array(self::extension($name), self::EDITABLE_EXTENSIONS, true)) {
            self::fail_and_redirect($current, 'Only safe text, HTML, CSS, JavaScript, JSON and configuration files can be created.');
        }

        if (file_exists($target)) {
            self::fail_and_redirect($current, 'A file or folder with that name already exists.');
        }

        if (@file_put_contents($target, '') === false) {
            self::fail_and_redirect($current, 'The file could not be created. Check server permissions.');
        }

        @chmod($target, 0644);
        self::redirect_with_notice($current, 'File created successfully.');
    }

    private static function upload_files(string $current): void
    {
        $folder = self::resolve_existing($current);
        if (is_wp_error($folder) || !is_dir($folder)) {
            self::fail_and_redirect($current, is_wp_error($folder) ? $folder : 'Invalid destination folder.');
        }

        if (!is_writable($folder)) {
            self::fail_and_redirect($current, 'The destination folder is not writable by PHP.');
        }

        if (empty($_FILES['files']) || !isset($_FILES['files']['name'])) {
            self::fail_and_redirect($current, 'No files were selected.');
        }

        $names = (array) $_FILES['files']['name'];
        $tmp_names = (array) $_FILES['files']['tmp_name'];
        $errors = (array) $_FILES['files']['error'];
        $uploaded = 0;
        $failed = [];

        foreach ($names as $index => $original_name) {
            $name = sanitize_file_name((string) $original_name);
            $tmp = isset($tmp_names[$index]) ? (string) $tmp_names[$index] : '';
            $error = isset($errors[$index]) ? (int) $errors[$index] : UPLOAD_ERR_NO_FILE;

            if ($error !== UPLOAD_ERR_OK) {
                $failed[] = $name !== '' ? $name : 'unnamed file';
                continue;
            }

            if (!self::valid_item_name($name) || self::blocked_extension($name)) {
                $failed[] = $name !== '' ? $name : 'blocked file';
                continue;
            }

            $target = self::resolve_new_item($current, $name);
            if (is_wp_error($target) || file_exists($target) || !is_uploaded_file($tmp)) {
                $failed[] = $name;
                continue;
            }

            if (@move_uploaded_file($tmp, $target)) {
                @chmod($target, 0644);
                $uploaded++;
            } else {
                $failed[] = $name;
            }
        }

        if ($uploaded === 0) {
            self::fail_and_redirect($current, 'No files were uploaded. Executable files, duplicate names and server-rejected uploads are blocked.');
        }

        $message = sprintf('%d file(s) uploaded successfully.', $uploaded);
        if ($failed !== []) {
            $message .= ' Some files were skipped: ' . implode(', ', array_slice($failed, 0, 5));
        }

        self::redirect_with_notice($current, $message, $failed === [] ? 'success' : 'warning');
    }

    private static function save_file(string $current): void
    {
        $file_relative = isset($_POST['file']) ? (string) wp_unslash($_POST['file']) : '';
        $file = self::resolve_existing($file_relative);

        if (is_wp_error($file)) {
            self::fail_and_redirect($current, $file);
        }

        if (!self::editable_file($file)) {
            self::fail_and_redirect($current, 'This file type cannot be edited, or the file is larger than 2 MB.');
        }

        if (!is_writable($file)) {
            self::fail_and_redirect($current, 'The file is not writable by PHP.');
        }

        $content = isset($_POST['content']) ? (string) wp_unslash($_POST['content']) : '';
        if (strlen($content) > self::MAX_EDIT_BYTES) {
            self::fail_and_redirect($current, 'The edited content is larger than 2 MB.');
        }

        if (@file_put_contents($file, $content, LOCK_EX) === false) {
            self::fail_and_redirect($current, 'The file could not be saved.');
        }

        self::redirect_with_notice($current, 'File saved successfully.');
    }

    private static function rename_item(string $current): void
    {
        $item_relative = isset($_POST['item']) ? (string) wp_unslash($_POST['item']) : '';
        $new_name = isset($_POST['new_name']) ? (string) wp_unslash($_POST['new_name']) : '';
        $source = self::resolve_existing($item_relative);

        if (is_wp_error($source)) {
            self::fail_and_redirect($current, $source);
        }

        if (!self::valid_item_name($new_name)) {
            self::fail_and_redirect($current, 'The new name is invalid.');
        }

        if (is_file($source) && self::blocked_extension($new_name)) {
            self::fail_and_redirect($current, 'Renaming a file to an executable or server-configuration extension is blocked.');
        }

        $destination = self::resolve_new_item($current, $new_name);
        if (is_wp_error($destination)) {
            self::fail_and_redirect($current, $destination);
        }

        if (file_exists($destination)) {
            self::fail_and_redirect($current, 'A file or folder with that name already exists.');
        }

        if (!@rename($source, $destination)) {
            self::fail_and_redirect($current, 'The item could not be renamed. Check server permissions.');
        }

        self::redirect_with_notice($current, 'Item renamed successfully.');
    }

    private static function delete_item(string $current): void
    {
        $item_relative = isset($_POST['item']) ? (string) wp_unslash($_POST['item']) : '';
        $target = self::resolve_existing($item_relative);

        if (is_wp_error($target)) {
            self::fail_and_redirect($current, $target);
        }

        if ($target === self::root_path()) {
            self::fail_and_redirect($current, 'The wp-content root folder cannot be deleted.');
        }

        if (!self::delete_recursive($target)) {
            self::fail_and_redirect($current, 'The item could not be deleted. Check server permissions.');
        }

        self::redirect_with_notice($current, 'Item deleted successfully.');
    }

    private static function delete_recursive(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }

        if (!is_dir($path)) {
            return false;
        }

        $items = scandir($path);
        if ($items === false) {
            return false;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            if (!self::delete_recursive($path . '/' . $item)) {
                return false;
            }
        }

        return @rmdir($path);
    }

    public static function handle_download(): void
    {
        self::require_access();

        $file_relative = isset($_GET['file']) ? (string) wp_unslash($_GET['file']) : '';
        check_admin_referer(self::DOWNLOAD_ACTION . '|' . $file_relative);

        $file = self::resolve_existing($file_relative);
        if (is_wp_error($file) || !is_file($file) || !is_readable($file)) {
            wp_die('The requested file is unavailable.', 'Download failed', ['response' => 404]);
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) filesize($file));
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($file)));
        readfile($file);
        exit;
    }

    public static function handle_zip_download(): void
    {
        self::require_access();

        $item_relative = isset($_GET['item']) ? (string) wp_unslash($_GET['item']) : '';
        check_admin_referer(self::ZIP_ACTION . '|' . $item_relative);

        $folder = self::resolve_existing($item_relative);
        if (is_wp_error($folder) || !is_dir($folder) || !is_readable($folder)) {
            wp_die('The requested folder is unavailable.', 'Download failed', ['response' => 404]);
        }

        if (!class_exists('ZipArchive')) {
            wp_die('The PHP ZipArchive extension is not available on this server, so folders cannot be zipped.', 'Download failed', ['response' => 501]);
        }

        $base_name = basename($folder);
        if ($base_name === '' || $base_name === '.' || $base_name === '/') {
            $base_name = 'wp-content';
        }

        $tmp_file = wp_tempnam('wlsfm-zip');
        if (!$tmp_file) {
            wp_die('A temporary file could not be created for the archive.', 'Download failed', ['response' => 500]);
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp_file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp_file);
            wp_die('The archive could not be created.', 'Download failed', ['response' => 500]);
        }

        self::add_folder_to_zip($zip, $folder, $base_name);
        $zip->close();

        if (!is_file($tmp_file) || filesize($tmp_file) === 0) {
            @unlink($tmp_file);
            wp_die('The archive is empty or could not be finalized.', 'Download failed', ['response' => 500]);
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/zip');
        header('Content-Length: ' . (string) filesize($tmp_file));
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($base_name . '.zip'));
        readfile($tmp_file);
        @unlink($tmp_file);
        exit;
    }

    private static function add_folder_to_zip(ZipArchive $zip, string $folder, string $local_root): void
    {
        $folder = rtrim(str_replace('\\', '/', $folder), '/');
        $zip->addEmptyDir($local_root);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $path = str_replace('\\', '/', $item->getPathname());

            if (is_link($path)) {
                continue;
            }

            $local = $local_root . '/' . ltrim(substr($path, strlen($folder)), '/');

            if ($item->isDir()) {
                $zip->addEmptyDir($local);
            } elseif ($item->isFile() && is_readable($path)) {
                $zip->addFile($path, $local);
            }
        }
    }

    private static function zip_url(string $item): string
    {
        return wp_nonce_url(
            add_query_arg([
                'action' => self::ZIP_ACTION,
                'item' => $item,
            ], admin_url('admin-post.php')),
            self::ZIP_ACTION . '|' . $item
        );
    }

    private static function readable_size(int $bytes): string
    {
        return size_format($bytes, 2);
    }

    private static function parent_path(string $relative): string
    {
        if ($relative === '') {
            return '';
        }

        $parent = dirname($relative);
        return $parent === '.' ? '' : str_replace('\\', '/', $parent);
    }

    private static function breadcrumbs(string $relative): void
    {
        echo '<div class="wlsfm-breadcrumbs">';
        echo '<a href="' . esc_url(self::page_url('')) . '">wp-content</a>';

        if ($relative !== '') {
            $built = '';
            foreach (explode('/', $relative) as $part) {
                $built = ltrim($built . '/' . $part, '/');
                echo '<span>/</span><a href="' . esc_url(self::page_url($built)) . '">' . esc_html($part) . '</a>';
            }
        }

        echo '</div>';
    }

    private static function render_notice(): void
    {
        if (!isset($_GET['wlsfm_notice'])) {
            return;
        }

        $message = rawurldecode((string) wp_unslash($_GET['wlsfm_notice']));
        $type = isset($_GET['wlsfm_type']) ? sanitize_key((string) wp_unslash($_GET['wlsfm_type'])) : 'success';
        $class = 'notice-success';

        if ($type === 'error') {
            $class = 'notice-error';
        } elseif ($type === 'warning') {
            $class = 'notice-warning';
        }

        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    public static function render_page(): void
    {
        self::require_access();

        $relative = self::current_relative_path();
        $current = self::resolve_existing($relative);
        if (is_wp_error($current) || !is_dir($current)) {
            $relative = '';
            $current = self::root_path();
        }

        $edit_relative = isset($_GET['edit']) ? (string) wp_unslash($_GET['edit']) : '';
        $edit_file = $edit_relative !== '' ? self::resolve_existing($edit_relative) : null;

        echo '<div class="wrap wlsfm-wrap">';
        echo '<h1>SiteShield Safe File Manager</h1>';
        echo '<p class="description">Restricted to <code>wp-content</code>. PHP/executable uploads and edits are blocked.</p>';
        self::render_notice();
        self::render_styles();
        self::breadcrumbs($relative);
        self::render_diagnostics($current);

        if ($edit_file && !is_wp_error($edit_file) && self::editable_file($edit_file)) {
            self::render_editor($relative, $edit_relative, $edit_file);
        } else {
            self::render_toolbar($relative);
            self::render_listing($relative, $current);
        }

        echo '</div>';
    }

    private static function render_diagnostics(string $current): void
    {
        $checks = [
            'PHP' => PHP_VERSION,
            'Current folder' => is_writable($current) ? 'Writable' : 'Read only',
            'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
            'post_max_size' => (string) ini_get('post_max_size'),
            'memory_limit' => (string) ini_get('memory_limit'),
            'ZipArchive' => class_exists('ZipArchive') ? 'Available' : 'Unavailable',
        ];

        echo '<details class="wlsfm-diagnostics"><summary>Server compatibility</summary><div class="wlsfm-checks">';
        foreach ($checks as $label => $value) {
            echo '<div><strong>' . esc_html($label) . '</strong><span>' . esc_html($value) . '</span></div>';
        }
        echo '</div></details>';
    }

    private static function render_toolbar(string $relative): void
    {
        $action = admin_url('admin-post.php');

        echo '<div class="wlsfm-toolbar">';
        echo '<form method="post" action="' . esc_url($action) . '">';
        wp_nonce_field(self::ACTION_NAME);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_NAME) . '">';
        echo '<input type="hidden" name="operation" value="create_folder">';
        echo '<input type="hidden" name="path" value="' . esc_attr($relative) . '">';
        echo '<input type="text" name="name" placeholder="New folder name" required>';
        submit_button('Create folder', 'secondary', 'submit', false);
        echo '</form>';

        echo '<form method="post" action="' . esc_url($action) . '">';
        wp_nonce_field(self::ACTION_NAME);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_NAME) . '">';
        echo '<input type="hidden" name="operation" value="create_file">';
        echo '<input type="hidden" name="path" value="' . esc_attr($relative) . '">';
        echo '<input type="text" name="name" placeholder="New file, e.g. notes.txt" required>';
        submit_button('Create file', 'secondary', 'submit', false);
        echo '</form>';

        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url($action) . '">';
        wp_nonce_field(self::ACTION_NAME);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_NAME) . '">';
        echo '<input type="hidden" name="operation" value="upload">';
        echo '<input type="hidden" name="path" value="' . esc_attr($relative) . '">';
        echo '<input type="file" name="files[]" multiple required>';
        submit_button('Upload', 'primary', 'submit', false);
        echo '</form>';

        echo '<div class="wlsfm-toolbar-cell">';
        echo '<a class="button button-secondary" href="' . esc_url(self::zip_url($relative)) . '">Download this folder as ZIP</a>';
        echo '</div>';
        echo '</div>';
    }

    private static function render_listing(string $relative, string $current): void
    {
        $items = scandir($current);
        if ($items === false) {
            echo '<div class="notice notice-error"><p>This folder cannot be read.</p></div>';
            return;
        }

        $rows = [];
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $absolute = $current . '/' . $name;
            $rows[] = [
                'name' => $name,
                'path' => ltrim($relative . '/' . $name, '/'),
                'absolute' => $absolute,
                'is_dir' => is_dir($absolute),
                'is_link' => is_link($absolute),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['is_dir'] !== $b['is_dir']) {
                return $a['is_dir'] ? -1 : 1;
            }
            return strnatcasecmp($a['name'], $b['name']);
        });

        echo '<div class="wlsfm-table-wrap"><table class="widefat striped wlsfm-table"><thead><tr>';
        echo '<th>Name</th><th>Type</th><th>Size</th><th>Modified</th><th>Permissions</th><th>Actions</th>';
        echo '</tr></thead><tbody>';

        if ($relative !== '') {
            echo '<tr><td><a href="' . esc_url(self::page_url(self::parent_path($relative))) . '">📁 ..</a></td><td>Folder</td><td>—</td><td>—</td><td>—</td><td></td></tr>';
        }

        if ($rows === []) {
            echo '<tr><td colspan="6">This folder is empty.</td></tr>';
        }

        foreach ($rows as $row) {
            $stat = @stat($row['absolute']);
            $size = $row['is_dir'] ? '—' : self::readable_size((int) @filesize($row['absolute']));
            $modified = $stat ? wp_date('Y-m-d H:i:s', (int) $stat['mtime']) : '—';
            $permissions = substr(sprintf('%o', @fileperms($row['absolute'])), -4);
            $icon = $row['is_dir'] ? '📁' : '📄';
            $name_output = esc_html($row['name']);

            if ($row['is_dir']) {
                $name_output = '<a href="' . esc_url(self::page_url($row['path'])) . '">' . $icon . ' ' . $name_output . '</a>';
            } else {
                $name_output = $icon . ' ' . $name_output;
            }

            echo '<tr>';
            echo '<td>' . $name_output . ($row['is_link'] ? ' <em>(link)</em>' : '') . '</td>';
            echo '<td>' . esc_html($row['is_dir'] ? 'Folder' : strtoupper(self::extension($row['name']) ?: 'File')) . '</td>';
            echo '<td>' . esc_html($size) . '</td>';
            echo '<td>' . esc_html($modified) . '</td>';
            echo '<td><code>' . esc_html($permissions) . '</code></td>';
            echo '<td class="wlsfm-actions">';

            if (!$row['is_dir']) {
                $download = wp_nonce_url(
                    add_query_arg([
                        'action' => self::DOWNLOAD_ACTION,
                        'file' => $row['path'],
                    ], admin_url('admin-post.php')),
                    self::DOWNLOAD_ACTION . '|' . $row['path']
                );
                echo '<a class="button button-small" href="' . esc_url($download) . '">Download</a>';

                if (self::editable_file($row['absolute'])) {
                    echo '<a class="button button-small" href="' . esc_url(self::page_url($relative, ['edit' => $row['path']])) . '">Edit</a>';
                }
            } elseif (!$row['is_link']) {
                echo '<a class="button button-small" href="' . esc_url(self::zip_url($row['path'])) . '">Download ZIP</a>';
            }

            self::render_rename_form($relative, $row['path'], $row['name']);
            self::render_delete_form($relative, $row['path'], $row['name']);
            echo '</td></tr>';
        }

        echo '</tbody></table></div>';
    }

    private static function render_rename_form(string $current, string $item, string $name): void
    {
        echo '<form class="wlsfm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION_NAME);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_NAME) . '">';
        echo '<input type="hidden" name="operation" value="rename">';
        echo '<input type="hidden" name="path" value="' . esc_attr($current) . '">';
        echo '<input type="hidden" name="item" value="' . esc_attr($item) . '">';
        echo '<input type="text" name="new_name" value="' . esc_attr($name) . '" required aria-label="New name">';
        echo '<button type="submit" class="button button-small">Rename</button>';
        echo '</form>';
    }

    private static function render_delete_form(string $current, string $item, string $name): void
    {
        echo '<form class="wlsfm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Delete ' . esc_js($name) . '? This cannot be undone.\');">';
        wp_nonce_field(self::ACTION_NAME);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_NAME) . '">';
        echo '<input type="hidden" name="operation" value="delete">';
        echo '<input type="hidden" name="path" value="' . esc_attr($current) . '">';
        echo '<input type="hidden" name="item" value="' . esc_attr($item) . '">';
        echo '<button type="submit" class="button button-small wlsfm-delete">Delete</button>';
        echo '</form>';
    }

    private static function render_editor(string $current, string $file_relative, string $file): void
    {
        $content = file_get_contents($file);
        if ($content === false) {
            echo '<div class="notice notice-error"><p>The file could not be read.</p></div>';
            return;
        }

        echo '<div class="wlsfm-editor">';
        echo '<h2>Editing: <code>' . esc_html($file_relative) . '</code></h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION_NAME);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_NAME) . '">';
        echo '<input type="hidden" name="operation" value="save_file">';
        echo '<input type="hidden" name="path" value="' . esc_attr($current) . '">';
        echo '<input type="hidden" name="file" value="' . esc_attr($file_relative) . '">';
        echo '<textarea name="content" rows="28" spellcheck="false">' . esc_textarea($content) . '</textarea>';
        echo '<p><button type="submit" class="button button-primary">Save file</button> ';
        echo '<a class="button" href="' . esc_url(self::page_url($current)) . '">Cancel</a></p>';
        echo '</form></div>';
    }

    private static function render_styles(): void
    {
        echo '<style>
            .wlsfm-wrap{max-width:1500px}.wlsfm-breadcrumbs{display:flex;gap:8px;align-items:center;padding:12px 16px;background:#fff;border:1px solid #dcdcde;margin:16px 0;font-size:14px;overflow:auto}.wlsfm-toolbar{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin:16px 0}.wlsfm-toolbar form,.wlsfm-toolbar-cell{display:flex;gap:8px;align-items:center;background:#fff;border:1px solid #dcdcde;padding:12px}.wlsfm-toolbar-cell .button{margin:0}.wlsfm-toolbar input[type=text]{min-width:0;flex:1}.wlsfm-toolbar .button{margin:0}.wlsfm-table-wrap{overflow:auto;background:#fff}.wlsfm-table td,.wlsfm-table th{vertical-align:middle}.wlsfm-actions{display:flex;gap:6px;align-items:center;min-width:520px}.wlsfm-inline-form{display:inline-flex;gap:4px;align-items:center;margin:0}.wlsfm-inline-form input[type=text]{width:145px}.wlsfm-delete{color:#b32d2e!important;border-color:#b32d2e!important}.wlsfm-editor textarea{width:100%;font-family:Consolas,Monaco,monospace;font-size:13px;line-height:1.55;tab-size:4}.wlsfm-diagnostics{background:#fff;border:1px solid #dcdcde;padding:10px 14px;margin:12px 0}.wlsfm-diagnostics summary{cursor:pointer;font-weight:600}.wlsfm-checks{display:grid;grid-template-columns:repeat(3,minmax(180px,1fr));gap:8px;margin-top:12px}.wlsfm-checks div{display:flex;justify-content:space-between;gap:12px;padding:8px;background:#f6f7f7}.wlsfm-checks span{text-align:right}@media(max-width:1000px){.wlsfm-toolbar{grid-template-columns:1fr}.wlsfm-checks{grid-template-columns:1fr 1fr}}@media(max-width:600px){.wlsfm-checks{grid-template-columns:1fr}.wlsfm-toolbar form{align-items:stretch;flex-direction:column}}
        </style>';
    }
}

SiteShield_Safe_File_Manager::boot();
