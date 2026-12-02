<?php
/**
 * "Background sending" status view on Tools -> AI4D Topics Bulk (spec 6.5),
 * with its "Run now" AJAX handler and the "Retry failed" admin-post handler.
 * Admin-only. Never throws into the page.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AI4D_Topics_Runner_Status {

    const NONCE_RUN_NOW = 'ai4d_topics_runner_now';
    const NONCE_RETRY   = 'ai4d_topics_retry_failed';
    const ACTION_RETRY  = 'ai4d_topics_retry_failed';
    const MAX_LISTED    = 20;
    const MAX_ERRORS    = 5;

    /**
     * Log types that record a fault. An allow-list: success, skipped, cleared,
     * dry_run and runner (pass summary) rows are never listed, whatever types
     * are added later.
     */
    const FAILURE_TYPES = array( 'failure', 'warning', 'admin_error', 'bulk_error', 'render_error', 'runner_error' );

    const KINDS = array(
        'query_loop'      => 'Query Loop',
        'page_query_loop' => 'Query Loop (page)',
    );

    const WARNINGS = array(
        'no_query_loop'         => 'No usable Query Loop found in the consultation body',
        'unfiltered_query_loop' => 'The Query Loop has no tag or other filter, so it is not used',
        'builder_unavailable'   => 'The Query Loop could not be evaluated on this WordPress version',
    );

    // ------------------------------------------------------------- rendering

    public static function render_section(): void {
        try {
            self::render();
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
            echo '<p style="color:#a00"><strong>AI4D Topics:</strong> error rendering the background sending status - see Tools &rarr; AI4D Topics Log.</p>';
        }
    }

    /** Why the runner does not run, or null when it does. */
    private static function inactive_reason( array $settings ): ?string {
        if ( ! AI4D_Topics_Settings::runner_active( $settings ) ) {
            return 'no switch is on (send groups, send titles, similar articles, background post types)';
        }
        if ( ! empty( $settings['dry_run'] ) ) {
            return 'dry-run is on';
        }
        if ( AI4D_Topics_Settings::connection()['error'] !== null ) {
            return 'the connection is not configured';
        }
        return null;
    }

    private static function when( int $ts ): string {
        return function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s', $ts ) : date_i18n( 'Y-m-d H:i:s', $ts );
    }

    private static function render(): void {
        $settings = AI4D_Topics_Settings::get_all();
        $state    = AI4D_Topics_Runner::state();
        $reason   = self::inactive_reason( $settings );
        $now      = time();

        $scan = ( new AI4D_Topics_Runner() )->scan();
        $out_of_date = count( $scan['out_of_date'] ) + count( $scan['retry_waiting'] );
        $refused     = count( $scan['failed'] );

        $next = wp_next_scheduled( AI4D_Topics_Runner::HOOK );
        $down = AI4D_Topics_Extractor::toolkit_down_until();
        $last = is_array( $state['last_pass'] ) ? $state['last_pass'] : null;

        ?>
        <hr>
        <h2>Background sending</h2>
        <?php if ( $reason !== null ) : ?>
            <p><strong>Not active:</strong> <?php echo esc_html( $reason ); ?>.</p>
        <?php else : ?>
            <p><strong>Active.</strong></p>
        <?php endif; ?>

        <?php if ( isset( $_GET['ai4d_retried'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
            <div class="notice notice-info inline"><p><?php echo $_GET['ai4d_retried'] === '1' ? 'Failed and waiting articles were reset.' : 'Could not reset (expired link or missing permission).'; // phpcs:ignore WordPress.Security.NonceVerification ?></p></div>
        <?php endif; ?>

        <ul>
            <li>Last pass:
                <?php if ( $last ) : ?>
                    <?php echo esc_html( sprintf(
                        '%s - %s: sent %d, failed %d, skipped %d, suggestions refreshed %d',
                        self::when( (int) ( $last['at'] ?? 0 ) ),
                        (string) ( $last['status'] ?? '' ),
                        (int) ( $last['sent'] ?? 0 ),
                        (int) ( $last['failed'] ?? 0 ),
                        (int) ( $last['skipped'] ?? 0 ),
                        (int) ( $last['refreshed'] ?? 0 )
                    ) ); ?>
                <?php else : ?>none yet<?php endif; ?>
            </li>
            <li>Next scheduled run: <?php echo $next ? esc_html( self::when( (int) $next ) ) : 'none'; ?></li>
            <?php if ( $state['paused_until'] > $now ) : ?>
                <li>Sending paused until <?php echo esc_html( self::when( $state['paused_until'] ) ); ?></li>
            <?php endif; ?>
            <?php if ( $down > $now ) : ?>
                <li>Toolkit marked unavailable until <?php echo esc_html( self::when( $down ) ); ?></li>
            <?php endif; ?>
            <?php if ( $state['similar_paused_until'] > $now ) : ?>
                <li>Suggestions paused until <?php echo esc_html( self::when( $state['similar_paused_until'] ) ); ?></li>
            <?php endif; ?>
            <li>Out of date: <?php echo (int) $out_of_date; ?>
                (<?php echo (int) count( $scan['retry_waiting'] ); ?> waiting for a retry)</li>
            <li><?php echo (int) $refused; ?> refused<?php echo $state['systemic_level'] > 0 ? ' (possible systemic refusal)' : ''; ?></li>
            <li>Suggestions refreshed:
                <?php echo $state['refreshed_at'] > 0
                    ? esc_html( sprintf( '%d at %s', $state['refreshed_count'], self::when( $state['refreshed_at'] ) ) )
                    : 'not yet'; ?></li>
        </ul>

        <p>
            <button type="button" class="button" id="ai4d-runner-now">Run now</button>
            <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_RETRY ), self::NONCE_RETRY ) ); ?>">Retry failed</a>
            <span id="ai4d-runner-status" style="margin-left:8px"></span>
        </p>

        <?php self::render_consultations(); ?>
        <?php self::render_article_list( 'Ambiguous articles (in more than one consultation, so no group is sent)', AI4D_Topics_Consultations::ambiguous_ids() ); ?>
        <?php self::render_article_list( 'Sent, but the toolkit has no similarity row', AI4D_Topics_Suggestions::missing_after_resend_ids() ); ?>
        <?php self::render_errors(); ?>
        <?php
    }

    /**
     * Notices about the configured consultation parent page, from the raw
     * stored setting: each one independent of the others.
     *
     * @return string[]
     */
    private static function parent_page_notices(): array {
        $parent = (int) AI4D_Topics_Settings::get( 'consultation_parent_page' );
        if ( $parent <= 0 ) {
            return array();
        }
        $notices = array();
        $post    = get_post( $parent );
        if ( ! $post || $post->post_type !== 'page' ) {
            $notices[] = 'Consultation parent page #' . $parent . ' is missing: no consultations come from it; pick another page or None in the settings.';
        } elseif ( $post->post_status !== 'publish' ) {
            $notices[] = 'Consultation parent page #' . $parent . ' is not published: its child pages are still read; pick another page or None in the settings.';
        }
        if ( in_array( 'page', AI4D_Topics_Settings::processed_types(), true ) ) {
            $notices[] = 'Consultation parent page is ignored: pages are processed as articles.';
        }
        return $notices;
    }

    private static function render_consultations(): void {
        $rows = array();
        foreach ( AI4D_Topics_Consultations::members()['consultations'] as $id => $c ) {
            $rows[] = array(
                'id'      => (int) $id,
                'title'   => (string) $c['title'],
                'kind'    => self::KINDS[ $c['kind'] ?? 'query_loop' ] ?? (string) $c['kind'],
                'members' => count( $c['members'] ),
                'warning' => $c['warning'] !== null ? ( self::WARNINGS[ $c['warning'] ] ?? (string) $c['warning'] ) : '',
            );
        }
        foreach ( self::parent_consultations() as $id => $count ) {
            $post   = get_post( $id );
            $rows[] = array(
                'id'      => $id,
                'title'   => $post ? (string) $post->post_title : '',
                'kind'    => 'parent',
                'members' => $count,
                'warning' => '',
            );
        }
        ?>
        <h3>Consultations</h3>
        <?php foreach ( self::parent_page_notices() as $notice ) : ?>
            <p><?php echo esc_html( $notice ); ?></p>
        <?php endforeach; ?>
        <?php if ( ! $rows ) : ?>
            <p>None found.</p>
        <?php else : ?>
            <table class="widefat striped" style="max-width:900px">
                <thead><tr><th>ID</th><th>Title</th><th>Kind</th><th>Articles</th><th>Warning</th></tr></thead>
                <tbody>
                <?php foreach ( $rows as $r ) : ?>
                    <tr>
                        <td><?php echo (int) $r['id']; ?></td>
                        <td><?php echo esc_html( $r['title'] ); ?></td>
                        <td><?php echo esc_html( $r['kind'] ); ?></td>
                        <td><?php echo (int) $r['members']; ?></td>
                        <td><?php echo esc_html( $r['warning'] ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif;
    }

    /**
     * Parent-kind consultations: the distinct parents of the processed
     * background posts, with their child counts.
     *
     * @return array<int,int> parent ID => number of children
     */
    private static function parent_consultations(): array {
        global $wpdb;

        $settings = AI4D_Topics_Settings::get_all();
        $types    = array_slice( AI4D_Topics_Settings::processed_types( $settings ), 1 );
        $statuses = array_values( array_filter( (array) $settings['allowed_statuses'], 'is_string' ) );
        if ( ! $types || ! $statuses ) {
            return array();
        }

        $sql = "SELECT post_parent, COUNT(*) AS n FROM {$wpdb->posts}
                WHERE post_parent > 0
                AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')
                AND post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')
                GROUP BY post_parent ORDER BY post_parent ASC';
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $types, $statuses ) ) );

        $out = array();
        foreach ( (array) $rows as $row ) {
            if ( get_post( (int) $row->post_parent ) ) {
                $out[ (int) $row->post_parent ] = (int) $row->n;
            }
        }
        return $out;
    }

    /** @param int[] $ids */
    private static function render_article_list( string $heading, array $ids ): void {
        if ( ! $ids ) {
            return;
        }
        ?>
        <h3><?php echo esc_html( $heading ); ?> (<?php echo (int) count( $ids ); ?>)</h3>
        <ul>
            <?php foreach ( array_slice( $ids, 0, self::MAX_LISTED ) as $id ) : ?>
                <li><a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $id . '&action=edit' ) ); ?>"><?php echo esc_html( get_the_title( $id ) !== '' ? get_the_title( $id ) : '#' . $id ); ?></a> (<?php echo (int) $id; ?>)</li>
            <?php endforeach; ?>
            <?php if ( count( $ids ) > self::MAX_LISTED ) : ?>
                <li>... and <?php echo (int) ( count( $ids ) - self::MAX_LISTED ); ?> more</li>
            <?php endif; ?>
        </ul>
        <?php
    }

    private static function render_errors(): void {
        $rows = array();
        foreach ( AI4D_Topics_Log::get_all() as $e ) {
            if ( ! in_array( $e['type'] ?? '', self::FAILURE_TYPES, true ) ) {
                continue;
            }
            $rows[] = $e;
            if ( count( $rows ) >= self::MAX_ERRORS ) {
                break;
            }
        }
        ?>
        <h3>Last errors</h3>
        <?php if ( ! $rows ) : ?>
            <p>None.</p>
        <?php else : ?>
            <table class="widefat striped" style="max-width:900px">
                <tbody>
                <?php foreach ( $rows as $e ) : ?>
                    <tr>
                        <td><?php echo esc_html( self::when( (int) ( $e['timestamp'] ?? 0 ) ) ); ?></td>
                        <td><?php echo esc_html( (string) ( $e['type'] ?? '' ) ); ?></td>
                        <td><?php echo (int) ( $e['post_id'] ?? 0 ) ?: ''; ?></td>
                        <td><?php echo esc_html( (string) ( $e['message'] ?? '' ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif;
    }

    // -------------------------------------------------------------- handlers

    /** AJAX: one background pass, same code and lock as cron. JSON = the pass summary. */
    public function ajax_run_now(): void {
        if ( ! check_ajax_referer( self::NONCE_RUN_NOW, 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce' ), 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Insufficient permissions' ), 403 );
        }
        // The send happens outside the try: wp_send_json_* ends the request.
        $summary = null;
        try {
            $start   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
            $summary = ( new AI4D_Topics_Runner() )->run_pass( $start );
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'run now error: ' . $e->getMessage() );
        }
        if ( $summary === null ) {
            wp_send_json_error( array( 'message' => 'Server error' ) );
        }
        wp_send_json_success( $summary );
    }

    /** Nonce + capability, then clear every refusal and retry time. True when done. */
    public function handle_retry_failed(): bool {
        if ( ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( $_REQUEST['_wpnonce'], self::NONCE_RETRY ) ) {
            return false;
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        try {
            AI4D_Topics_Runner::retry_failed();
            return true;
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'retry failed error: ' . $e->getMessage() );
            return false;
        }
    }

    public function handle_retry_failed_and_redirect(): void {
        $ok = $this->handle_retry_failed();
        wp_safe_redirect( add_query_arg( 'ai4d_retried', $ok ? '1' : '0', admin_url( 'tools.php?page=' . AI4D_Topics_Bulk_Reextract::PAGE_SLUG ) ) );
        exit;
    }
}
