<?php
/**
 * Plugin Name: Sandbox HTTP log (dev only)
 * Description: Logs every HTTP request WordPress's HTTP API is asked to make
 *              (host, whether WordPress blocks it, the calling plugin) to
 *              wp-content/sandbox-http.log. Only logs; never changes a request.
 *
 * Dev only (dev/wp-local, mounted read-only as a must-use plugin). This is
 * visibility, not the guard: a plugin that uses raw curl or sockets bypasses
 * the WordPress HTTP API and is not seen here. The guard is the Docker
 * network (internal: true), which check-sandbox.sh verifies.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Runs first on pre_http_request (before any plugin can answer the request
 * itself), returns $pre unchanged.
 */
function ai4d_sandbox_http_log( $pre, $args, $url ) {
    try {
        $host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
        $port = wp_parse_url( (string) $url, PHP_URL_PORT );

        $blocked = 'unknown';
        if ( class_exists( 'WP_Http' ) ) {
            $http    = new WP_Http();
            $blocked = $http->block_request( (string) $url ) ? 'blocked' : 'allowed';
        }

        $method = is_array( $args ) && isset( $args['method'] ) ? (string) $args['method'] : 'GET';
        $line   = sprintf(
            "%s %s %s%s %s caller=%s\n",
            gmdate( 'Y-m-d\TH:i:s\Z' ),
            preg_replace( '/[^A-Z]/', '', strtoupper( $method ) ),
            $host !== '' ? $host : '(no host)',
            $port ? ':' . (int) $port : '',
            $blocked,
            ai4d_sandbox_http_caller()
        );
        // Never let a logging problem reach the request.
        @file_put_contents( WP_CONTENT_DIR . '/sandbox-http.log', $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore
    } catch ( \Throwable $e ) {
        // Logging only: ignore.
    }
    return $pre;
}
add_filter( 'pre_http_request', 'ai4d_sandbox_http_log', PHP_INT_MIN, 3 );

/**
 * The first plugin, mu-plugin or theme in the backtrace (outside this file
 * and WordPress core), e.g. "plugins/ai4d-topics"; "core" if none.
 */
function ai4d_sandbox_http_caller(): string {
    $roots = array();
    if ( defined( 'WP_PLUGIN_DIR' ) ) {
        $roots['plugins'] = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
    }
    if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
        $roots['mu-plugins'] = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/';
    }
    if ( function_exists( 'get_theme_root' ) ) {
        $roots['themes'] = wp_normalize_path( get_theme_root() ) . '/';
    }
    $self = wp_normalize_path( __FILE__ );

    foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $frame ) { // phpcs:ignore
        if ( empty( $frame['file'] ) ) {
            continue;
        }
        $file = wp_normalize_path( $frame['file'] );
        if ( $file === $self ) {
            continue;
        }
        foreach ( $roots as $kind => $root ) {
            if ( strpos( $file, $root ) === 0 ) {
                $rest = substr( $file, strlen( $root ) );
                $slug = strtok( $rest, '/' );
                return $kind . '/' . $slug;
            }
        }
    }
    return 'core';
}
