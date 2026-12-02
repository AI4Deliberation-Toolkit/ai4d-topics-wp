<?php
/**
 * Settings module — defaults, sanitization, and option access.
 *
 * Per spec D10 (adaptability), every "what to process" and "how to display"
 * decision is exposed as a setting so site structural changes don't require
 * code changes.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AI4D_Topics_Settings {

    const OPTION_KEY = 'ai4d_topics_settings';

    const ALLOWED_SHAPES = array( 'compact', 'hierarchy', 'chips', 'parents_only' );
    const ALLOWED_UNINSTALL = array( 'keep_meta', 'remove_everything' );

    // 'direct' calls the toolkit at backend_url; 'gateway' calls it through the AI4D gateway.
    const MODES = array( 'direct', 'gateway' );

    // The only min_percentile values the similar call may forward (tuning only).
    const SIMILAR_PERCENTILES = array( '90', '95', '99', '99.9' );

    // Write-only in the settings form: never rendered; an empty post keeps the stored value.
    const KEY_FIELDS = array( 'toolkit_key', 'gateway_key' );

    public function defaults(): array {
        return array(
            'connection_mode'     => 'direct',
            // The direct-mode Toolkit URL (key name kept from before 0.1.12).
            'backend_url'         => '',
            'toolkit_key'         => '',
            'gateway_url'         => '',
            'gateway_key'         => '',
            'post_type'           => 'post',
            'include_tag'         => '',
            'exclude_tags'        => array( 'deliberation' ),
            'allowed_statuses'    => array( 'publish' ),
            'allowed_authors'     => array(),
            'dry_run'             => false,
            'display_shape'       => 'compact',
            'display_top_n'       => 5,
            'display_min_score'   => 2.0,
            'display_show_header' => true,
            'display_header_text' => 'Θεματικές ενότητες',
            'display_ai_disclosure_text' => 'AI-generated',
            'uninstall_behavior'  => 'keep_meta',
            // 0.2.0: consultation groups, titles, background runner, similar articles.
            'send_groups'         => false,
            'send_titles'         => false,
            'background_post_types' => array(),
            'consultation_tag'    => 'deliberation',
            // 0.3.1: consultations as child pages of this page (0 = none).
            'consultation_parent_page' => 0,
            'skip_titles'         => array(),
            'similar_show'        => false,
            'similar_count'       => '',
            'similar_header_text' => 'Σχετικά άρθρα από άλλες διαβουλεύσεις',
            'similar_min_percentile' => '',
            // 0.3.0: same-consultation section and the title-prefix exclusion.
            'similar_same_show'   => false,
            'similar_same_count'  => '',
            'similar_same_header_text' => 'Σχετικά άρθρα από την ίδια διαβούλευση',
            'similar_same_min_percentile' => '',
            'similar_exclude_prefixes' => array(),
        );
    }

    public static function get_all(): array {
        $instance = new self();
        $saved    = get_option( self::OPTION_KEY, array() );
        if ( ! is_array( $saved ) ) {
            $saved = array();
        }
        return array_merge( $instance->defaults(), $saved );
    }

    public static function get( string $key ) {
        $all = self::get_all();
        return $all[ $key ] ?? null;
    }

    /**
     * The active connection: which base URL and key the API client uses.
     *
     * Read on every call, so a mode switch applies from the next call on.
     * Gateway mode never falls back to direct: an empty gateway URL or key
     * is reported as gateway_not_configured.
     *
     * @return array{mode: string, base_url: string, key: string, error: ?string}
     */
    public static function connection(): array {
        $s    = self::get_all();
        $mode = in_array( $s['connection_mode'], self::MODES, true ) ? $s['connection_mode'] : 'direct';

        if ( $mode === 'gateway' ) {
            $base_url = (string) $s['gateway_url'];
            $key      = (string) $s['gateway_key'];
            $error    = ( $base_url === '' || $key === '' ) ? 'gateway_not_configured' : null;
        } else {
            $base_url = (string) $s['backend_url'];
            $key      = (string) $s['toolkit_key'];
            $error    = $base_url === '' ? 'backend_url_not_configured' : null;
        }

        return array( 'mode' => $mode, 'base_url' => $base_url, 'key' => $key, 'error' => $error );
    }

    public static function sanitize( array $input ): array {
        $instance = new self();
        $defaults = $instance->defaults();
        $merged   = array_merge( $defaults, $input );

        $merged['backend_url'] = self::sanitize_url( $merged['backend_url'] );
        $merged['gateway_url'] = self::sanitize_url( $merged['gateway_url'] );

        if ( ! in_array( $merged['connection_mode'], self::MODES, true ) ) {
            $merged['connection_mode'] = $defaults['connection_mode'];
        }

        // Keys: WP replaces the whole option with this output, and the form
        // never renders a key, so carry the stored key over unless a new one
        // is typed or the clear box is ticked. Must stay idempotent: WP runs
        // this twice on the first save of the option.
        $stored = get_option( self::OPTION_KEY, array() );
        if ( ! is_array( $stored ) ) {
            $stored = array();
        }
        foreach ( self::KEY_FIELDS as $field ) {
            $kept  = isset( $stored[ $field ] ) && is_string( $stored[ $field ] ) ? $stored[ $field ] : '';
            $typed = isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) ? trim( (string) $input[ $field ] ) : '';

            if ( $typed !== '' ) {
                // The key goes into an HTTP header: printable ASCII, no spaces or line breaks.
                if ( preg_match( '/^[\x21-\x7E]{1,256}\z/', $typed ) ) {
                    $merged[ $field ] = $typed;
                } else {
                    // Invalid typed key: keep the stored one, even with the clear box ticked.
                    $merged[ $field ] = $kept;
                    if ( function_exists( 'add_settings_error' ) ) {
                        add_settings_error(
                            self::OPTION_KEY,
                            $field . '_invalid',
                            ( $field === 'toolkit_key' ? 'Toolkit' : 'Gateway' ) . ' key not saved: it may contain only printable ASCII characters, no spaces or line breaks.'
                        );
                    }
                }
            } elseif ( ! empty( $input[ $field . '_clear' ] ) ) {
                $merged[ $field ] = '';
            } else {
                $merged[ $field ] = $kept;
            }
        }

        // post_type: lowercase, sanitize as key
        $merged['post_type'] = is_scalar( $merged['post_type'] ) ? sanitize_key( (string) $merged['post_type'] ) : '';
        if ( $merged['post_type'] === '' ) {
            $merged['post_type'] = $defaults['post_type'];
        }

        // include_tag: trim + lowercase (slug-like)
        $merged['include_tag'] = is_scalar( $merged['include_tag'] ) ? strtolower( trim( (string) $merged['include_tag'] ) ) : '';

        // exclude_tags: accept string (comma-separated) or array; trim, lowercase, dedupe
        $tags = $merged['exclude_tags'];
        if ( is_string( $tags ) ) {
            $tags = explode( ',', $tags );
        }
        if ( ! is_array( $tags ) ) {
            $tags = array();
        }
        $tags = array_map( function ( $t ) {
            return is_scalar( $t ) ? strtolower( trim( (string) $t ) ) : '';
        }, $tags );
        $tags = array_filter( $tags, function ( $t ) { return $t !== ''; } );
        $merged['exclude_tags'] = array_values( array_unique( $tags ) );

        // allowed_statuses: array of post status keys; default to publish
        $statuses = $merged['allowed_statuses'];
        if ( ! is_array( $statuses ) || empty( $statuses ) ) {
            $statuses = $defaults['allowed_statuses'];
        }
        $merged['allowed_statuses'] = array_values( array_unique( array_map( 'sanitize_key', $statuses ) ) );

        // allowed_authors: array of int user IDs
        $authors = $merged['allowed_authors'];
        if ( ! is_array( $authors ) ) {
            $authors = array();
        }
        // array_filter drops 0s — absint('foo') === 0 and user ID 0 is invalid in WP.
        $merged['allowed_authors'] = array_values( array_unique( array_filter( array_map( 'absint', $authors ) ) ) );

        // dry_run: bool
        $merged['dry_run'] = (bool) $merged['dry_run'];

        // display_shape
        if ( ! in_array( $merged['display_shape'], self::ALLOWED_SHAPES, true ) ) {
            $merged['display_shape'] = $defaults['display_shape'];
        }

        // display_top_n: clamp to 1..20
        $n = (int) $merged['display_top_n'];
        $merged['display_top_n'] = max( 1, min( 20, $n ) );

        // display_min_score: float, clamp to 0..10. Hides leaves with score below
        // this on the public page. Default 2.0 (empirically the noise floor for
        // embedding-based extraction; tune per partner site).
        $min_score = (float) $merged['display_min_score'];
        $merged['display_min_score'] = max( 0.0, min( 10.0, $min_score ) );

        // display_show_header: bool
        $merged['display_show_header'] = (bool) $merged['display_show_header'];

        // display_header_text: plain text, no HTML. Consumers MUST esc_html() on output.
        $merged['display_header_text'] = is_scalar( $merged['display_header_text'] )
            ? sanitize_text_field( (string) $merged['display_header_text'] )
            : '';

        // display_ai_disclosure_text: plain text shown next to the header (empty disables it).
        // Consumers MUST esc_html() on output.
        $merged['display_ai_disclosure_text'] = is_scalar( $merged['display_ai_disclosure_text'] )
            ? sanitize_text_field( (string) $merged['display_ai_disclosure_text'] )
            : '';

        // uninstall_behavior
        if ( ! in_array( $merged['uninstall_behavior'], self::ALLOWED_UNINSTALL, true ) ) {
            $merged['uninstall_behavior'] = $defaults['uninstall_behavior'];
        }

        // send_groups, send_titles, similar_show: bool
        foreach ( array( 'send_groups', 'send_titles', 'similar_show', 'similar_same_show' ) as $flag ) {
            $merged[ $flag ] = (bool) $merged[ $flag ];
        }

        // background_post_types: registered post-type keys, plus ones already stored
        // while unregistered (a plugin deactivated for a while; every use skips
        // unregistered types). Never the inline type.
        $types  = is_array( $merged['background_post_types'] ) ? $merged['background_post_types'] : array();
        $stored_types = is_array( $stored['background_post_types'] ?? null ) ? $stored['background_post_types'] : array();
        $stored_types = array_map( function ( $t ) {
            return is_scalar( $t ) ? sanitize_key( (string) $t ) : '';
        }, $stored_types );
        $keep   = array();
        foreach ( $types as $type ) {
            $type = is_scalar( $type ) ? sanitize_key( (string) $type ) : '';
            if ( $type !== '' && $type !== $merged['post_type']
                && ( post_type_exists( $type ) || in_array( $type, $stored_types, true ) ) ) {
                $keep[] = $type;
            }
        }
        $merged['background_post_types'] = array_values( array_unique( $keep ) );

        // consultation_tag: slug
        $merged['consultation_tag'] = is_scalar( $merged['consultation_tag'] ) ? sanitize_title( trim( (string) $merged['consultation_tag'] ) ) : '';
        if ( $merged['consultation_tag'] === '' ) {
            $merged['consultation_tag'] = $defaults['consultation_tag'];
        }

        // consultation_parent_page: the stored value is kept as posted back even
        // when its page is unpublished or gone; a new value must be a page.
        $parent = is_scalar( $merged['consultation_parent_page'] ) ? (int) $merged['consultation_parent_page'] : 0;
        if ( $parent <= 0 ) {
            $parent = 0;
        } elseif ( $parent !== (int) ( $stored['consultation_parent_page'] ?? 0 ) ) {
            $found  = get_post( $parent );
            $parent = ( $found instanceof WP_Post && $found->post_type === 'page' ) ? $parent : 0;
        }
        $merged['consultation_parent_page'] = $parent;

        // skip_titles, similar_exclude_prefixes: one per line
        $merged['skip_titles']              = self::sanitize_lines( $merged['skip_titles'] );
        $merged['similar_exclude_prefixes'] = self::sanitize_lines( $merged['similar_exclude_prefixes'] );

        // similar_count, similar_same_count: '' (use the default) or 1..5
        $merged['similar_count']      = self::sanitize_count( $merged['similar_count'] );
        $merged['similar_same_count'] = self::sanitize_count( $merged['similar_same_count'] );

        // similar_header_text, similar_same_header_text: plain text. Consumers MUST esc_html() on output.
        foreach ( array( 'similar_header_text', 'similar_same_header_text' ) as $field ) {
            $merged[ $field ] = is_scalar( $merged[ $field ] )
                ? sanitize_text_field( (string) $merged[ $field ] )
                : '';
        }

        // similar_min_percentile, similar_same_min_percentile: '' or one of SIMILAR_PERCENTILES
        foreach ( array( 'similar_min_percentile', 'similar_same_min_percentile' ) as $field ) {
            $pct = is_scalar( $merged[ $field ] ) ? trim( (string) $merged[ $field ] ) : '';
            $merged[ $field ] = in_array( $pct, self::SIMILAR_PERCENTILES, true ) ? $pct : '';
        }

        // Restrict to declared schema — drops any unknown keys from $input,
        // including the posted-only *_key_clear boxes.
        return array_intersect_key( $merged, $defaults );
    }

    /**
     * True when any 0.2.0 switch is on: groups, titles, the similar block, or
     * a background type. Settings default to the stored ones.
     */
    public static function runner_active( ?array $settings = null ): bool {
        $s = $settings ?? self::get_all();
        return ! empty( $s['send_groups'] )
            || ! empty( $s['send_titles'] )
            || ! empty( $s['similar_show'] )
            || ! empty( $s['background_post_types'] );
    }

    /**
     * The consultation parent page ID, or 0 when none is set or pages are
     * processed as articles (the setting is ignored then).
     */
    public static function consultation_parent( ?array $settings = null ): int {
        $s      = $settings ?? self::get_all();
        $parent = is_scalar( $s['consultation_parent_page'] ?? 0 ) ? (int) ( $s['consultation_parent_page'] ?? 0 ) : 0;
        if ( $parent <= 0 || in_array( 'page', self::processed_types( $s ), true ) ) {
            return 0;
        }
        return $parent;
    }

    /**
     * Post types the plugin processes: the inline type first, then the
     * background types registered right now (the stored setting is untouched).
     *
     * @return string[]
     */
    public static function processed_types( ?array $settings = null ): array {
        $s     = $settings ?? self::get_all();
        $types = array( (string) $s['post_type'] );
        $bg    = is_array( $s['background_post_types'] ?? null ) ? $s['background_post_types'] : array();
        foreach ( $bg as $type ) {
            if ( is_string( $type ) && ! in_array( $type, $types, true ) && post_type_exists( $type ) ) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Comparable form of a title: entities decoded, tags stripped, whitespace
     * (incl. U+00A0) collapsed, case-folded, Greek accents removed.
     */
    public static function normalise_title( string $title ): string {
        $t = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $t = wp_strip_all_tags( $t );
        $c = preg_replace( '/[\s\x{00A0}]+/u', ' ', $t );
        $t = trim( is_string( $c ) ? $c : $t );
        if ( function_exists( 'mb_convert_case' ) ) {
            $t = mb_convert_case( $t, defined( 'MB_CASE_FOLD' ) ? MB_CASE_FOLD : MB_CASE_LOWER, 'UTF-8' );
        } else {
            $t = strtolower( $t );
        }
        // Full case folding decomposes ΐ/ΰ (and NFD input is already split): drop combining marks.
        $m = preg_replace( '/\p{Mn}+/u', '', $t );
        if ( is_string( $m ) ) {
            $t = $m;
        }
        return strtr( $t, array(
            'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ώ' => 'ω',
            'ϊ' => 'ι', 'ΐ' => 'ι', 'ϋ' => 'υ', 'ΰ' => 'υ',
        ) );
    }

    public static function is_skip_title( string $title, ?array $settings = null ): bool {
        $s    = $settings ?? self::get_all();
        $norm = self::normalise_title( $title );
        if ( $norm === '' || empty( $s['skip_titles'] ) || ! is_array( $s['skip_titles'] ) ) {
            return false;
        }
        foreach ( $s['skip_titles'] as $skip ) {
            if ( is_string( $skip ) && self::normalise_title( $skip ) === $norm ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Items shown in one similar-articles section: the configured 1..5, or the
     * default (3 other, 2 same) when empty, missing or not a number.
     */
    public static function similar_limit( array $settings, string $section ): int {
        $key     = $section === 'same' ? 'similar_same_count' : 'similar_count';
        $default = $section === 'same' ? 2 : 3;
        $value   = self::sanitize_count( $settings[ $key ] ?? '' );
        return $value === '' ? $default : $value;
    }

    /**
     * True when the title starts with a similar_exclude_prefixes entry, as a
     * whole word (what follows is the end, whitespace or punctuation).
     */
    public static function has_excluded_prefix( string $title, ?array $settings = null ): bool {
        $s        = $settings ?? self::get_all();
        $prefixes = $s['similar_exclude_prefixes'] ?? array();
        $norm     = self::normalise_title( $title );
        if ( $norm === '' || ! is_array( $prefixes ) ) {
            return false;
        }
        foreach ( $prefixes as $prefix ) {
            if ( ! is_string( $prefix ) ) {
                continue;
            }
            $p = self::normalise_title( $prefix );
            if ( $p === '' || strpos( $norm, $p ) !== 0 ) {
                continue;
            }
            $rest = substr( $norm, strlen( $p ) );
            if ( $rest === '' || preg_match( '/^[\s\p{P}]/u', $rest ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Textarea string (one per line) or array: trimmed, empties dropped, deduped.
     */
    private static function sanitize_lines( $value ): array {
        if ( is_string( $value ) ) {
            $value = preg_split( '/\R/u', $value );
        }
        if ( ! is_array( $value ) ) {
            return array();
        }
        $clean = array();
        foreach ( $value as $line ) {
            $line = is_scalar( $line ) ? trim( sanitize_text_field( (string) $line ) ) : '';
            if ( $line !== '' ) {
                $clean[] = $line;
            }
        }
        return array_values( array_unique( $clean ) );
    }

    /**
     * '' (not set) or an int clamped to 1..5. Anything not numeric is ''.
     */
    private static function sanitize_count( $value ) {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $v = trim( (string) $value );
        if ( $v === '' || ! is_numeric( $v ) ) {
            return '';
        }
        return max( 1, min( 5, (int) $v ) );
    }

    /**
     * A base URL: must be http(s); trailing slash stripped; anything else becomes ''.
     */
    private static function sanitize_url( $value ): string {
        $url = is_scalar( $value ) ? trim( (string) $value ) : '';
        if ( $url !== '' && ! preg_match( '#^https?://#i', $url ) ) {
            $url = '';
        }
        return rtrim( $url, '/' );
    }
}
