<?php
class Mock_Bulk_Extractor extends AI4D_Topics_Extractor {
    public $processed = array();
    /** Simulate a successful extraction: record the call, write success meta. */
    public function run( int $post_id, string $source = 'save' ): string {
        $this->processed[] = $post_id;
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array( array( 'slug' => 'x', 'score' => 3 ) ) ) );
        delete_post_meta( $post_id, '_ai4d_extraction_error' );
        return 'sent';
    }
}

class Mock_Bulk_Skip_Extractor extends AI4D_Topics_Extractor {
    /** Simulate run() deciding to skip (gate reason written to error meta). */
    public function run( int $post_id, string $source = 'save' ): string {
        update_post_meta( $post_id, '_ai4d_extraction_error', 'skipped: excluded_tag_matched' );
        return 'skipped';
    }
}

class Mock_Bulk_Fail_Extractor extends AI4D_Topics_Extractor {
    /** Simulate a backend failure (raw error in error meta, no 'skipped:' prefix). */
    public function run( int $post_id, string $source = 'save' ): string {
        update_post_meta( $post_id, '_ai4d_extraction_error', 'backend error 500' );
        return 'failed_unavailable';
    }
}

class Mock_Bulk_CancelMidrun_Extractor extends AI4D_Topics_Extractor {
    /** The bulk instance to cancel from inside run(), simulating a concurrent cancel. */
    public $bulk = null;
    public function run( int $post_id, string $source = 'save' ): string {
        if ( $this->bulk !== null ) {
            $this->bulk->cancel(); // concurrent cancel arrives mid-step
            $this->bulk = null;
        }
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array() ) );
        delete_post_meta( $post_id, '_ai4d_extraction_error' );
        return 'sent';
    }
}

class Test_Bulk_Reextract extends WP_UnitTestCase {

    public function setUp(): void {
        parent::setUp();
        update_option( 'ai4d_topics_settings', AI4D_Topics_Settings::get_all() );
    }

    public function tearDown(): void {
        delete_option( 'ai4d_topics_settings' );
        delete_option( 'ai4d_topics_bulk_ids' );
        delete_option( 'ai4d_topics_bulk_progress' );
        delete_option( AI4D_Topics_Lock::OPTION );
        parent::tearDown();
    }

    public function test_default_progress_is_idle() {
        $bulk = new AI4D_Topics_Bulk_Reextract();
        $p = $bulk->get_progress();
        $this->assertSame( 'idle', $p['status'] );
        $this->assertSame( 0, $p['cursor'] );
        $this->assertSame( 0, $p['total'] );
    }

    public function test_build_id_set_all_returns_eligible_posts() {
        $a = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $b = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $draft = $this->factory->post->create( array( 'post_status' => 'draft' ) );

        $bulk = new AI4D_Topics_Bulk_Reextract();
        $ids = $bulk->build_id_set( 'all' );

        $this->assertContains( $a, $ids );
        $this->assertContains( $b, $ids );
        $this->assertNotContains( $draft, $ids ); // allowed_statuses defaults to ['publish']
    }

    public function test_build_id_set_excludes_deliberation_tagged() {
        $kept = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $excluded = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $excluded, array( 'deliberation' ), true );

        $bulk = new AI4D_Topics_Bulk_Reextract();
        $ids = $bulk->build_id_set( 'all' );

        $this->assertContains( $kept, $ids );
        $this->assertNotContains( $excluded, $ids );
    }

    public function test_build_id_set_extracted_only_includes_posts_with_topics_meta() {
        $with = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $without = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $with, '_ai4d_topics', wp_json_encode( array() ) ); // even '[]' counts

        $bulk = new AI4D_Topics_Bulk_Reextract();
        $ids = $bulk->build_id_set( 'extracted' );

        $this->assertContains( $with, $ids );
        $this->assertNotContains( $without, $ids );
    }

    public function test_preview_reports_eligible_and_excluded_counts() {
        $e1 = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $e2 = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $x  = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $x, array( 'deliberation' ), true );

        $bulk = new AI4D_Topics_Bulk_Reextract();
        $preview = $bulk->preview( 'all' );

        $this->assertSame( 2, $preview['eligible'] );
        $this->assertSame( 1, $preview['excluded_by_tag'] );
        $this->assertSame( 'all', $preview['mode'] );
    }

    public function test_preview_excluded_count_zero_when_no_exclude_tags() {
        update_option( 'ai4d_topics_settings', array_merge(
            AI4D_Topics_Settings::get_all(),
            array( 'exclude_tags' => array() )
        ) );
        $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $preview = ( new AI4D_Topics_Bulk_Reextract() )->preview( 'all' );
        $this->assertSame( 0, $preview['excluded_by_tag'] );
    }

    public function test_preview_excluded_by_tag_respects_include_tag_population() {
        // include_tag set: only posts carrying 'gov' are in the eligible pool.
        update_option( 'ai4d_topics_settings', array_merge(
            AI4D_Topics_Settings::get_all(),
            array( 'include_tag' => 'gov' ) // exclude_tags stays default ['deliberation']
        ) );

        // Has exclude tag but NOT the include tag -> outside the pool, must NOT count.
        $outside = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $outside, array( 'deliberation' ), true );

        // Would be eligible (has include tag) except it also carries the exclude tag -> counts.
        $inside = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $inside, array( 'deliberation', 'gov' ), true );

        $preview = ( new AI4D_Topics_Bulk_Reextract() )->preview( 'all' );
        $this->assertSame( 1, $preview['excluded_by_tag'] );
    }

    public function test_progress_options_are_not_autoloaded() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $bulk = new AI4D_Topics_Bulk_Reextract();
        $bulk->start( 'all' );
        $autoload = wp_load_alloptions();
        $this->assertArrayNotHasKey( 'ai4d_topics_bulk_progress', $autoload );
        $this->assertArrayNotHasKey( 'ai4d_topics_bulk_ids', $autoload );
    }

    public function test_start_enqueues_ids_and_sets_running() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $bulk = new AI4D_Topics_Bulk_Reextract();
        $p = $bulk->start( 'all' );

        $this->assertSame( 'running', $p['status'] );
        $this->assertSame( 2, $p['total'] );
        $this->assertSame( 0, $p['cursor'] );
        $this->assertCount( 2, get_option( 'ai4d_topics_bulk_ids' ) );
    }

    public function test_start_with_empty_set_is_done_immediately() {
        $bulk = new AI4D_Topics_Bulk_Reextract();
        $p = $bulk->start( 'all' );
        $this->assertSame( 'done', $p['status'] );
        $this->assertSame( 0, $p['total'] );
    }

    public function test_start_rejects_invalid_mode() {
        $bulk = new AI4D_Topics_Bulk_Reextract();
        $this->expectException( InvalidArgumentException::class );
        $bulk->start( 'bogus' );
    }

    public function test_cancel_resets_to_cancelled_and_clears_ids() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $bulk = new AI4D_Topics_Bulk_Reextract();
        $bulk->start( 'all' );
        $bulk->cancel();

        $p = $bulk->get_progress();
        $this->assertSame( 'cancelled', $p['status'] );
        $this->assertFalse( get_option( 'ai4d_topics_bulk_ids', false ) );
    }

    public function test_process_step_advances_cursor_and_counts_success() {
        $ids = array(
            $this->factory->post->create( array( 'post_status' => 'publish' ) ),
            $this->factory->post->create( array( 'post_status' => 'publish' ) ),
            $this->factory->post->create( array( 'post_status' => 'publish' ) ),
        );
        $mock = new Mock_Bulk_Extractor();
        $bulk = new AI4D_Topics_Bulk_Reextract( $mock );
        $bulk->start( 'all' );

        $p = $bulk->process_step();

        // CHUNK_MAX is 5, so all 3 process in one step here.
        $this->assertSame( 3, $p['cursor'] );
        $this->assertSame( 3, $p['succeeded'] );
        $this->assertSame( 'done', $p['status'] );
        $this->assertCount( 3, $mock->processed );
    }

    public function test_process_step_is_idempotent_when_done() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $mock = new Mock_Bulk_Extractor();
        $bulk = new AI4D_Topics_Bulk_Reextract( $mock );
        $bulk->start( 'all' );
        $bulk->process_step();           // -> done
        $p = $bulk->process_step();      // second call must be a no-op

        $this->assertSame( 'done', $p['status'] );
        $this->assertCount( 1, $mock->processed ); // not re-processed
    }

    public function test_process_step_does_nothing_when_cancelled() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $mock = new Mock_Bulk_Extractor();
        $bulk = new AI4D_Topics_Bulk_Reextract( $mock );
        $bulk->start( 'all' );
        $bulk->cancel();
        $bulk->process_step();
        $this->assertCount( 0, $mock->processed );
    }

    public function test_process_step_counts_skipped() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $bulk = new AI4D_Topics_Bulk_Reextract( new Mock_Bulk_Skip_Extractor() );
        $bulk->start( 'all' );
        $p = $bulk->process_step();
        $this->assertSame( 1, $p['skipped'] );
        $this->assertSame( 0, $p['succeeded'] );
        $this->assertSame( 0, $p['failed'] );
    }

    public function test_process_step_counts_failed() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $bulk = new AI4D_Topics_Bulk_Reextract( new Mock_Bulk_Fail_Extractor() );
        $bulk->start( 'all' );
        $p = $bulk->process_step();
        $this->assertSame( 1, $p['failed'] );
        $this->assertSame( 0, $p['succeeded'] );
        $this->assertSame( 0, $p['skipped'] );
    }

    public function test_process_step_spans_multiple_chunks() {
        for ( $i = 0; $i < 6; $i++ ) {
            $this->factory->post->create( array( 'post_status' => 'publish' ) );
        }
        $mock = new Mock_Bulk_Extractor();
        $bulk = new AI4D_Topics_Bulk_Reextract( $mock );
        $bulk->start( 'all' );

        $p1 = $bulk->process_step(); // CHUNK_MAX=5 -> 5 done, still running
        $this->assertSame( 'running', $p1['status'] );
        $this->assertSame( 5, $p1['cursor'] );
        $this->assertCount( 5, $mock->processed );

        $p2 = $bulk->process_step(); // remaining 1 -> done; counters persist across steps
        $this->assertSame( 'done', $p2['status'] );
        $this->assertSame( 6, $p2['cursor'] );
        $this->assertSame( 6, $p2['succeeded'] );
        $this->assertCount( 6, $mock->processed );
    }

    public function test_can_run_true_for_admin_false_for_editor() {
        $bulk = new AI4D_Topics_Bulk_Reextract();

        $admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin );
        $this->assertTrue( $bulk->can_run() );

        $editor = $this->factory->user->create( array( 'role' => 'editor' ) );
        wp_set_current_user( $editor );
        $this->assertFalse( $bulk->can_run() );

        wp_set_current_user( 0 );
    }

    public function test_register_page_adds_tools_submenu() {
        $admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin );

        ( new AI4D_Topics_Bulk_Reextract() )->register_page();

        global $submenu;
        $found = false;
        foreach ( $submenu['tools.php'] ?? array() as $item ) {
            if ( $item[2] === 'ai4d-topics-bulk' ) {
                $found = true;
                break;
            }
        }
        $this->assertTrue( $found, 'Bulk submenu not registered under Tools' );
    }

    public function test_render_page_dies_for_non_admin() {
        $editor = $this->factory->user->create( array( 'role' => 'editor' ) );
        wp_set_current_user( $editor );

        $this->expectException( WPDieException::class );
        ( new AI4D_Topics_Bulk_Reextract() )->render_page();
    }

    public function test_render_page_warns_when_gateway_mode_incomplete() {
        $admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin );
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'backend_url' => 'https://tk.example.com' ) );

        ob_start();
        ( new AI4D_Topics_Bulk_Reextract() )->render_page();
        $out = ob_get_clean();

        $this->assertStringContainsString( 'gateway URL or key', $out );
    }

    public function test_render_page_has_no_config_notice_for_gateway_only_configuration() {
        $admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin );
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );

        ob_start();
        ( new AI4D_Topics_Bulk_Reextract() )->render_page();
        $out = ob_get_clean();

        $this->assertStringNotContainsString( 'notice-error', $out );
    }

    public function test_time_budget_follows_mode() {
        update_option( 'ai4d_topics_settings', array( 'backend_url' => 'https://tk.example.com' ) );
        $this->assertSame( 20, ( new AI4D_Topics_Bulk_Reextract() )->time_budget() );
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );
        $this->assertSame( 15, ( new AI4D_Topics_Bulk_Reextract() )->time_budget() );
    }

    public function test_render_page_warns_when_dry_run_enabled() {
        $admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin );
        update_option( 'ai4d_topics_settings', array_merge(
            AI4D_Topics_Settings::get_all(),
            array( 'dry_run' => true )
        ) );

        ob_start();
        ( new AI4D_Topics_Bulk_Reextract() )->render_page();
        $out = ob_get_clean();

        $this->assertStringContainsString( 'dry-run', $out );
    }

    public function test_process_step_does_not_resurrect_a_cancelled_run() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $mock = new Mock_Bulk_CancelMidrun_Extractor();
        $bulk = new AI4D_Topics_Bulk_Reextract( $mock );
        $mock->bulk = $bulk; // run() will cancel mid-step on the first post

        $bulk->start( 'all' );
        $bulk->process_step();

        // The concurrent cancel must win: status stays 'cancelled', not resurrected to done/running.
        $this->assertSame( 'cancelled', $bulk->get_progress()['status'] );
    }

    // ---- shared eligibility and the run lock (Task 10) ----

    public function test_build_id_set_uses_shared_eligibility() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array(
            'background_post_types' => array( 'ogd_article' ),
            'skip_titles'           => array( 'General remarks' ),
        ) ) );

        $ogd     = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'publish', 'post_content' => 'Body' ) );
        $post    = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body' ) );
        $empty   = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => '' ) );
        $skipped = $this->factory->post->create( array( 'post_status' => 'publish', 'post_title' => 'General  REMARKS', 'post_content' => 'Body' ) );

        $ids = ( new AI4D_Topics_Bulk_Reextract() )->build_id_set( 'all' );
        unregister_post_type( 'ogd_article' );

        $this->assertContains( $ogd, $ids );
        $this->assertContains( $post, $ids );
        $this->assertNotContains( $empty, $ids );
        $this->assertNotContains( $skipped, $ids );
    }

    public function test_step_with_lock_held_answers_busy_and_processes_nothing() {
        $a = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $extractor = new Mock_Bulk_Extractor();
        $bulk      = new AI4D_Topics_Bulk_Reextract( $extractor );
        $bulk->start( 'all' );

        $token = AI4D_Topics_Lock::acquire();
        $this->assertNotNull( $token );
        $p = $bulk->process_step();
        AI4D_Topics_Lock::release( $token );

        $this->assertTrue( $p['busy'] );
        $this->assertSame( 'running', $p['status'] );
        $this->assertSame( 0, $p['cursor'] );
        $this->assertSame( array(), $extractor->processed );

        // The lock was not ours to release: it is free again only after our release.
        $p = $bulk->process_step();
        $this->assertFalse( $p['busy'] );
        $this->assertSame( array( $a ), $extractor->processed );
    }

    public function test_step_releases_lock() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $bulk = new AI4D_Topics_Bulk_Reextract( new Mock_Bulk_Extractor() );
        $bulk->start( 'all' );
        $bulk->process_step();
        $this->assertFalse( AI4D_Topics_Lock::held() );
    }

    public function test_step_releases_lock_when_run_throws() {
        $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $extractor = new class() extends AI4D_Topics_Extractor {
            public function run( int $post_id, string $source = 'save' ): string {
                throw new RuntimeException( 'boom' );
            }
        };
        $bulk = new AI4D_Topics_Bulk_Reextract( $extractor );
        $bulk->start( 'all' );
        try {
            $bulk->process_step();
        } catch ( RuntimeException $e ) {
            // The ajax wrapper catches this; the lock must be free anyway.
        }
        $this->assertFalse( AI4D_Topics_Lock::held() );
    }
}
