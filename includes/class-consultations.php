<?php
/**
 * Works out which consultation an article belongs to (spec 6.3).
 *
 * Read-only: queries posts, never writes. Members are computed once per
 * request (or until reset()) and never cached persistently.
 */
class AI4D_Topics_Consultations {

    /** @var ?array */
    private static $memo = null;

    /** @var array<string, int[]> Published children per post type and parent, in listing order. */
    private static $children_memo = array();

    /** How many synced patterns may be nested when looking for Query Loops. */
    const MAX_PATTERN_DEPTH = 10;

    public static function reset(): void {
        self::$memo          = null;
        self::$children_memo = array();
    }

    /**
     * The IDs directly before and after an article in its consultation's
     * listing order (0, 1 or 2 IDs, before first). Background use only.
     *
     * @return int[]
     */
    public static function neighbours( WP_Post $post, string $group ): array {
        try {
            $parent = (int) $post->post_parent;
            if ( $parent > 0 && (string) $parent === $group ) {
                $key = $post->post_type . ':' . $parent;
                if ( ! isset( self::$children_memo[ $key ] ) ) {
                    $ids = get_posts( array(
                        'post_type'        => $post->post_type,
                        'post_parent'      => $parent,
                        'post_status'      => 'publish',
                        'orderby'          => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
                        'posts_per_page'   => -1,
                        'fields'           => 'ids',
                        'suppress_filters' => true,
                        'no_found_rows'    => true,
                    ) );
                    self::$children_memo[ $key ] = array_map( 'intval', $ids );
                }
                $list = self::$children_memo[ $key ];
            } else {
                $m    = self::members();
                $list = $m['consultations'][ (int) $group ]['members'] ?? array();
            }

            $pos = array_search( (int) $post->ID, $list, true );
            if ( $pos === false ) {
                return array();
            }
            $out = array();
            if ( $pos > 0 ) {
                $out[] = (int) $list[ $pos - 1 ];
            }
            if ( isset( $list[ $pos + 1 ] ) ) {
                $out[] = (int) $list[ $pos + 1 ];
            }
            return $out;
        } catch ( \Throwable $e ) {
            error_log( 'ai4d-topics: neighbours lookup failed: ' . $e->getMessage() );
            return array();
        }
    }

    /**
     * Consultations and the articles they list. Two rules: published posts
     * with the consultation tag (kind 'query_loop'), and published direct
     * child pages of the consultation parent page (kind 'page_query_loop').
     * The page part runs after the tagged part and is merged only when it
     * succeeds, so its failure leaves the tagged part intact.
     *
     * @return array{consultations: array<int, array{title: string, kind: 'query_loop'|'page_query_loop', members: int[], warning: ?string}>, owner: array<int, int[]>}
     */
    public static function members(): array {
        if ( self::$memo !== null ) {
            return self::$memo;
        }

        $consultations = array();
        $owner         = array();

        try {
            $settings = AI4D_Topics_Settings::get_all();
            $type     = (string) $settings['post_type'];
            $tag      = (string) $settings['consultation_tag'];

            if ( $tag !== '' && $type !== '' && post_type_exists( $type ) ) {
                $ids = get_posts( array(
                    'post_type'        => $type,
                    'post_status'      => 'publish',
                    'posts_per_page'   => -1,
                    'fields'           => 'ids',
                    'orderby'          => 'ID',
                    'order'            => 'ASC',
                    'no_found_rows'    => true,
                    'suppress_filters' => true,
                    'tax_query'        => array(
                        array( 'taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => array( $tag ) ),
                    ),
                ) );

                foreach ( $ids as $cid ) {
                    $cid                   = (int) $cid;
                    $entry                 = self::entry( $cid, 'query_loop', $type );
                    $consultations[ $cid ] = $entry;
                    foreach ( $entry['members'] as $member ) {
                        $owner[ $member ][] = $cid;
                    }
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'ai4d-topics: consultation lookup failed: ' . $e->getMessage() );
        }

        try {
            $settings = AI4D_Topics_Settings::get_all();
            $type     = (string) $settings['post_type'];
            $parent   = AI4D_Topics_Settings::consultation_parent( $settings );

            if ( $parent > 0 && $type !== '' && post_type_exists( $type ) ) {
                $pages          = self::page_consultations( $parent, $type );
                $consultations += $pages['consultations'];
                // Appended per article: an article listed by a tagged post and
                // a page has two owners, so it stays ambiguous.
                foreach ( $pages['owner'] as $member => $pids ) {
                    foreach ( $pids as $pid ) {
                        $owner[ $member ][] = $pid;
                    }
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'ai4d-topics: consultation page lookup failed: ' . $e->getMessage() );
        }

        self::$memo = array( 'consultations' => $consultations, 'owner' => $owner );
        return self::$memo;
    }

    /**
     * The published direct child pages of $parent as consultations, in ID
     * order, with their owner entries. Throws on a failed query; the caller
     * merges the result only when it returns.
     *
     * @return array{consultations: array<int, array{title: string, kind: string, members: int[], warning: ?string}>, owner: array<int, int[]>}
     */
    private static function page_consultations( int $parent, string $type ): array {
        $consultations = array();
        $owner         = array();

        $ids = get_posts( array(
            'post_type'        => 'page',
            'post_parent'      => $parent,
            'post_status'      => 'publish',
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'no_found_rows'    => true,
            'suppress_filters' => true,
        ) );

        foreach ( $ids as $pid ) {
            $pid                   = (int) $pid;
            $entry                 = self::entry( $pid, 'page_query_loop', $type );
            $consultations[ $pid ] = $entry;
            foreach ( $entry['members'] as $member ) {
                $owner[ $member ][] = $pid;
            }
        }

        return array( 'consultations' => $consultations, 'owner' => $owner );
    }

    /**
     * One consultation's entry: its title, the members of its Query Loops
     * (without itself), and its warning. A throw while reading the loops
     * gives no members and 'builder_unavailable'.
     *
     * @return array{title: string, kind: string, members: int[], warning: ?string}
     */
    private static function entry( int $cid, string $kind, string $type ): array {
        $post  = get_post( $cid );
        $entry = array(
            'title'   => $post ? (string) $post->post_title : '',
            'kind'    => $kind,
            'members' => array(),
            'warning' => null,
        );
        try {
            $result           = self::lookup( $post ? (string) $post->post_content : '', $type );
            $entry['members'] = array_values( array_diff( $result['members'], array( $cid ) ) );
            $entry['warning'] = $result['warning'];
        } catch ( \Throwable $e ) {
            $entry['members'] = array();
            $entry['warning'] = 'builder_unavailable';
        }
        return $entry;
    }

    /**
     * The group to send for an article: the decimal string of its
     * consultation's ID, or null (none, or more than one).
     */
    public static function group_for( WP_Post $post ): ?string {
        try {
            $parent = (int) $post->post_parent;
            if ( $parent !== 0 && get_post( $parent ) ) {
                return (string) $parent;
            }
            $m = self::members();
            if ( isset( $m['owner'][ $post->ID ] ) && count( $m['owner'][ $post->ID ] ) === 1 ) {
                return (string) $m['owner'][ $post->ID ][0];
            }
        } catch ( \Throwable $e ) {
            error_log( 'ai4d-topics: group lookup failed: ' . $e->getMessage() );
        }
        return null;
    }

    /**
     * Articles that fall in more than one consultation.
     *
     * @return int[]
     */
    public static function ambiguous_ids(): array {
        $out = array();
        foreach ( self::members()['owner'] as $article_id => $cids ) {
            if ( count( $cids ) > 1 ) {
                $out[] = (int) $article_id;
            }
        }
        sort( $out );
        return $out;
    }

    /**
     * Members of one consultation body: the union over its usable Query Loops.
     *
     * @return array{members: int[], warning: ?string}
     */
    private static function lookup( string $content, string $type ): array {
        if ( ! function_exists( 'build_query_vars_from_query_block' ) || ! class_exists( 'WP_Block' ) ) {
            return array( 'members' => array(), 'warning' => 'builder_unavailable' );
        }

        $loops   = array();
        $visited = array();
        self::collect_loops( parse_blocks( $content ), $loops, $visited );

        $members    = array();
        $usable     = 0;
        $unfiltered = 0;

        foreach ( $loops as $attrs ) {
            $block = new WP_Block(
                array( 'blockName' => 'core/post-template', 'attrs' => array(), 'innerBlocks' => array() ),
                array( 'query' => $attrs['query'] )
            );
            $vars = build_query_vars_from_query_block( $block, 1 );
            if ( ! is_array( $vars ) ) {
                continue;
            }
            if ( ! self::is_narrowing( $vars ) ) {
                $unfiltered++;
                continue;
            }
            $vars['post_type']           = $type;
            $vars['post_status']         = 'publish';
            $vars['posts_per_page']      = -1;
            $vars['fields']              = 'ids';
            $vars['no_found_rows']       = true;
            $vars['ignore_sticky_posts'] = true;
            unset( $vars['offset'], $vars['paged'] );

            $q = new WP_Query( $vars );
            foreach ( $q->posts as $id ) {
                $members[ (int) $id ] = true;
            }
            $usable++;
        }

        $warning = null;
        if ( $usable === 0 ) {
            $warning = $unfiltered > 0 ? 'unfiltered_query_loop' : 'no_query_loop';
        }
        return array( 'members' => array_keys( $members ), 'warning' => $warning );
    }

    /**
     * Collects Query Loop attrs from blocks, following synced patterns
     * (core/block with a ref) the way WordPress renders them. Never throws;
     * cycles are cut by $visited and depth by MAX_PATTERN_DEPTH.
     *
     * @param array<int, bool> $visited Pattern IDs already walked.
     */
    private static function collect_loops( array $blocks, array &$loops, array &$visited = array(), int $depth = 0 ): void {
        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) ) {
                continue;
            }
            $name  = $block['blockName'] ?? '';
            $attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
            if ( $name === 'core/query' ) {
                if ( isset( $attrs['query'] ) && is_array( $attrs['query'] ) && empty( $attrs['query']['inherit'] ) ) {
                    $loops[] = $attrs;
                }
            } elseif ( $name === 'core/block' && isset( $attrs['ref'] ) && is_int( $attrs['ref'] ) && $attrs['ref'] > 0 && $depth < self::MAX_PATTERN_DEPTH && empty( $visited[ $attrs['ref'] ] ) ) {
                $visited[ $attrs['ref'] ] = true;
                $pattern                  = get_post( $attrs['ref'] );
                if ( $pattern && $pattern->post_type === 'wp_block' && $pattern->post_status === 'publish' && empty( $pattern->post_password ) ) {
                    self::collect_loops( parse_blocks( (string) $pattern->post_content ), $loops, $visited, $depth + 1 );
                }
            }
            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
                self::collect_loops( $block['innerBlocks'], $loops, $visited, $depth );
            }
        }
    }

    /**
     * Decision 12: does the built query narrow the result? Exclusion-only
     * tax clauses do not count. Checks clauses, since core always sets tax_query.
     */
    private static function is_narrowing( array $vars ): bool {
        if ( isset( $vars['tax_query'] ) && is_array( $vars['tax_query'] ) && self::has_including_clause( $vars['tax_query'] ) ) {
            return true;
        }
        foreach ( array( 'tag_id', 'tag__in', 'cat', 'category__in', 'author', 'author__in', 's', 'post__in' ) as $key ) {
            if ( ! empty( $vars[ $key ] ) ) {
                return true;
            }
        }
        return false;
    }

    private static function has_including_clause( array $query ): bool {
        foreach ( $query as $key => $clause ) {
            if ( $key === 'relation' || ! is_array( $clause ) ) {
                continue;
            }
            if ( isset( $clause['taxonomy'] ) ) {
                $op = isset( $clause['operator'] ) ? strtoupper( (string) $clause['operator'] ) : 'IN';
                if ( $op === 'IN' || $op === 'AND' ) {
                    return true;
                }
                continue;
            }
            if ( self::has_including_clause( $clause ) ) {
                return true;
            }
        }
        return false;
    }
}
