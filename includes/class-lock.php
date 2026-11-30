<?php
/**
 * The background runner's lock: one option row holding "<token>|<expires>".
 *
 * Raw SQL on purpose (decision 17): add_option() checks and then does
 * INSERT ... ON DUPLICATE KEY UPDATE, so two racing callers would both win.
 * Every write is conditional on the exact stored value, and clears the option
 * caches so no later get_option() in this request sees a stale answer.
 */

defined( 'ABSPATH' ) || exit;

class AI4D_Topics_Lock {

    const OPTION = 'ai4d_topics_runner_lock';

    /** The token when the lock was taken, null when another run holds it. */
    public static function acquire( int $ttl = 300 ): ?string {
        global $wpdb;

        $token = wp_generate_password( 20, false );
        $value = $token . '|' . ( time() + $ttl );

        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
            self::OPTION,
            $value
        ) );
        $won = ( 1 === (int) $wpdb->rows_affected );

        if ( ! $won ) {
            $old = $wpdb->get_var( $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                self::OPTION
            ) );
            if ( $old !== null && self::expires( (string) $old ) <= time() ) {
                $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                    $value,
                    self::OPTION,
                    $old
                ) );
                $won = ( 1 === (int) $wpdb->rows_affected );
            }
        }

        self::clear_cache();
        return $won ? $token : null;
    }

    /** Frees the lock only when $token still owns it. */
    public static function release( string $token ): void {
        global $wpdb;

        $current = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::OPTION
        ) );
        if ( $current !== null && strpos( (string) $current, $token . '|' ) === 0 && $token !== '' ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                self::OPTION,
                $current
            ) );
        }
        self::clear_cache();
    }

    /** True while an unexpired lock exists. */
    public static function held(): bool {
        global $wpdb;

        $value = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::OPTION
        ) );
        return $value !== null && self::expires( (string) $value ) > time();
    }

    private static function expires( string $value ): int {
        $pos = strrpos( $value, '|' );
        return $pos === false ? 0 : (int) substr( $value, $pos + 1 );
    }

    private static function clear_cache(): void {
        wp_cache_delete( self::OPTION, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( 'alloptions', 'options' );
    }
}
