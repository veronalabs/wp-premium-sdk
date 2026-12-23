<?php

/**
 * Thin WordPress function stubs backed by VeronaLabs\WpPremiumSdk\Tests\WpStub.
 *
 * Loaded once by tests/bootstrap.php. Not a full mock library — just enough
 * surface area for the SDK classes under test.
 */

use VeronaLabs\WpPremiumSdk\Tests\WpStub;

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public function __construct(private string $code = '', private string $message = '') {}

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error($thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

if (! function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (! function_exists('add_filter')) {
    function add_filter(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        WpStub::$filters[$tag][$priority][] = $callback;

        return true;
    }
}

if (! function_exists('apply_filters')) {
    function apply_filters(string $tag, $value, ...$args)
    {
        if (empty(WpStub::$filters[$tag])) {
            return $value;
        }

        $byPriority = WpStub::$filters[$tag];
        ksort($byPriority);

        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = $callback($value, ...$args);
            }
        }

        return $value;
    }
}

if (! function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

if (! function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        if (is_array($value)) {
            return array_map('wp_unslash', $value);
        }

        return is_string($value) ? stripslashes($value) : $value;
    }
}

if (! function_exists('wp_parse_url')) {
    function wp_parse_url(string $url, int $component = -1)
    {
        return parse_url($url, $component);
    }
}

if (! function_exists('wp_json_encode')) {
    function wp_json_encode($data, int $options = 0, int $depth = 512)
    {
        return json_encode($data, $options, $depth);
    }
}

if (! function_exists('add_query_arg')) {
    function add_query_arg(array $args, string $url): string
    {
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $existing);
        $merged = array_merge($existing, $args);
        $query = http_build_query($merged);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').($parts['path'] ?? '').($query ? '?'.$query : '');
    }
}

if (! function_exists('home_url')) {
    function home_url(string $path = ''): string
    {
        return WpStub::$homeUrl.$path;
    }
}

if (! function_exists('admin_url')) {
    function admin_url(string $path = ''): string
    {
        return rtrim(WpStub::$homeUrl, '/').'/wp-admin/'.$path;
    }
}

if (! function_exists('network_home_url')) {
    function network_home_url(string $path = ''): string
    {
        return WpStub::$networkHomeUrl.$path;
    }
}

if (! function_exists('is_multisite')) {
    function is_multisite(): bool
    {
        return WpStub::$isMultisite;
    }
}

if (! function_exists('is_plugin_active_for_network')) {
    function is_plugin_active_for_network(string $plugin): bool
    {
        return in_array($plugin, WpStub::$networkActivatedPlugins, true);
    }
}

if (! function_exists('get_plugins')) {
    function get_plugins(): array
    {
        return WpStub::$plugins;
    }
}

if (! function_exists('wp_cache_delete')) {
    function wp_cache_delete($key, $group = ''): bool
    {
        // The stub reads options directly from the shared array.
        return false;
    }
}

if (! function_exists('get_option')) {
    function get_option(string $key, $default = false)
    {
        return WpStub::$options[$key] ?? $default;
    }
}

if (! function_exists('update_option')) {
    function update_option(string $key, $value, $autoload = null): bool
    {
        WpStub::$options[$key] = $value;

        return true;
    }
}

if (! function_exists('delete_option')) {
    function delete_option(string $key): bool
    {
        unset(WpStub::$options[$key]);

        return true;
    }
}

if (! function_exists('get_transient')) {
    function get_transient(string $key)
    {
        return WpStub::$transients[$key] ?? false;
    }
}

if (! function_exists('set_transient')) {
    function set_transient(string $key, $value, int $ttl = 0): bool
    {
        WpStub::$transients[$key] = $value;

        return true;
    }
}

if (! function_exists('delete_transient')) {
    function delete_transient(string $key): bool
    {
        unset(WpStub::$transients[$key]);

        return true;
    }
}

if (! function_exists('wp_remote_get')) {
    function wp_remote_get(string $url, array $args = [])
    {
        return _sdk_stub_http('GET', $url, $args);
    }
}

if (! function_exists('wp_remote_post')) {
    function wp_remote_post(string $url, array $args = [])
    {
        return _sdk_stub_http('POST', $url, $args);
    }
}

if (! function_exists('_sdk_stub_http')) {
    function _sdk_stub_http(string $method, string $url, array $args)
    {
        WpStub::$requestLog[] = ['method' => $method, 'url' => $url, 'args' => $args];

        $next = array_shift(WpStub::$responseQueue);

        if ($next === null) {
            return new WP_Error('no_response_queued', 'No stubbed response queued for '.$method.' '.$url);
        }

        [$status, $body, $headers] = $next;

        if ($body instanceof WP_Error) {
            return $body;
        }

        return [
            'response' => ['code' => $status, 'message' => 'OK'],
            'headers' => $headers,
            'body' => $body,
        ];
    }
}

if (! function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response): string
    {
        return $response['body'] ?? '';
    }
}

if (! function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response): int
    {
        return (int) ($response['response']['code'] ?? 0);
    }
}

if (! function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, string $header)
    {
        foreach ((array) ($response['headers'] ?? []) as $name => $value) {
            if (strtolower((string) $name) === strtolower($header)) {
                return $value;
            }
        }

        return '';
    }
}

if (! function_exists('get_site_transient')) {
    function get_site_transient(string $key)
    {
        return WpStub::$siteTransients[$key] ?? false;
    }
}

if (! function_exists('set_site_transient')) {
    function set_site_transient(string $key, $value, int $ttl = 0): bool
    {
        WpStub::$siteTransients[$key] = $value;

        return true;
    }
}

if (! function_exists('delete_site_transient')) {
    function delete_site_transient(string $key): bool
    {
        unset(WpStub::$siteTransients[$key]);

        return true;
    }
}

if (! function_exists('is_admin')) {
    function is_admin(): bool
    {
        return true;
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can(string $capability): bool
    {
        return ! in_array($capability, WpStub::$deniedCapabilities, true);
    }
}

if (! function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $queryArg = false, bool $stop = true)
    {
        return 1;
    }
}

if (! function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null, ?int $status = null): void
    {
        WpStub::$jsonResponses[] = ['success' => true, 'data' => $data, 'status' => $status];
    }
}

if (! function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, ?int $status = null): void
    {
        WpStub::$jsonResponses[] = ['success' => false, 'data' => $data, 'status' => $status];
    }
}

if (! function_exists('add_action')) {
    function add_action(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        return add_filter($tag, $callback, $priority, $acceptedArgs);
    }
}

if (! function_exists('get_site_option')) {
    function get_site_option(string $key, $default = false)
    {
        return WpStub::$siteOptions[$key] ?? $default;
    }
}

if (! function_exists('update_site_option')) {
    function update_site_option(string $key, $value): bool
    {
        WpStub::$siteOptions[$key] = $value;

        return true;
    }
}

if (! function_exists('delete_site_option')) {
    function delete_site_option(string $key): bool
    {
        unset(WpStub::$siteOptions[$key]);

        return true;
    }
}

if (! function_exists('is_main_site')) {
    function is_main_site(): bool
    {
        return WpStub::$isMainSite;
    }
}

if (! function_exists('get_sites')) {
    function get_sites(array $args = []): array
    {
        return array_keys(WpStub::$blogHomeUrls);
    }
}

if (! function_exists('get_blog_option')) {
    function get_blog_option(int $blogId, string $key, $default = false)
    {
        if ($blogId === WpStub::$currentBlogId) {
            return WpStub::$options[$key] ?? $default;
        }

        return WpStub::$blogOptions[$blogId][$key] ?? $default;
    }
}

if (! function_exists('get_home_url')) {
    function get_home_url(?int $blogId = null, string $path = ''): string
    {
        if ($blogId === null || $blogId === WpStub::$currentBlogId) {
            return WpStub::$homeUrl.$path;
        }

        return (WpStub::$blogHomeUrls[$blogId] ?? WpStub::$homeUrl).$path;
    }
}

if (! function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return WpStub::$currentUserId;
    }
}

if (! function_exists('get_main_site_id')) {
    function get_main_site_id(): int
    {
        return 1;
    }
}

if (! function_exists('get_current_blog_id')) {
    function get_current_blog_id(): int
    {
        return WpStub::$currentBlogId;
    }
}

if (! function_exists('switch_to_blog')) {
    function switch_to_blog(int $blogId): bool
    {
        WpStub::switchBlog($blogId, true);

        return true;
    }
}

if (! function_exists('restore_current_blog')) {
    function restore_current_blog(): bool
    {
        $previous = array_pop(WpStub::$blogStack);

        if ($previous === null) {
            return false;
        }

        $home = $previous['home'];
        WpStub::switchBlog($previous['blog']);
        WpStub::$homeUrl = $home;
        WpStub::$isMainSite = $previous['main'];

        return true;
    }
}

if (! function_exists('wp_is_file_mod_allowed')) {
    function wp_is_file_mod_allowed(string $context): bool
    {
        return WpStub::$fileModsAllowed;
    }
}

if (! function_exists('get_filesystem_method')) {
    function get_filesystem_method(array $args = [], $context = '', bool $allowRelaxedFileOwnership = false): string
    {
        return WpStub::$filesystemMethod;
    }
}

if (! function_exists('request_filesystem_credentials')) {
    function request_filesystem_credentials($formPostUrl, $type = '', $error = false, $context = '', $extraFields = null, $allowRelaxedFileOwnership = false)
    {
        if (WpStub::$filesystemCredentials === false) {
            echo '<form>FTP credentials</form>';
        }

        return WpStub::$filesystemCredentials;
    }
}

if (! function_exists('WP_Filesystem')) {
    function WP_Filesystem($args = false, $context = false, $allowRelaxedFileOwnership = false): bool
    {
        return $args !== false;
    }
}

if (! function_exists('do_action')) {
    function do_action(string $tag, ...$args): void
    {
        WpStub::$actionLog[] = [$tag, $args];

        if (empty(WpStub::$filters[$tag])) {
            return;
        }

        $byPriority = WpStub::$filters[$tag];
        ksort($byPriority);

        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as $callback) {
                $callback(...$args);
            }
        }
    }
}
