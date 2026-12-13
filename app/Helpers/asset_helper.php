<?php

/**
 * Asset Helper
 * Versioned URLs for the app's own CSS/JS so browsers fetch a fresh copy after every
 * change instead of running a stale cached file.
 */

if (! function_exists('asset_url')) {
    /**
     * base_url() for a file under the project root (e.g. 'public/js/app.js'), with ?v=<last modified>.
     */
    function asset_url(string $path): string
    {
        $file = ROOTPATH . ltrim($path, '/');

        return base_url($path) . (is_file($file) ? '?v=' . filemtime($file) : '');
    }
}
