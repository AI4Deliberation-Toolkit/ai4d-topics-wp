<?php
class Test_Lock extends AI4D_Topics_Test_Case {

    const OPT = 'ai4d_topics_runner_lock';

    public function tearDown(): void {
        global $wpdb;
        $wpdb->delete( $wpdb->options, array( 'option_name' => self::OPT ) );
        wp_cache_delete( self::OPT, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        parent::tearDown();
    }

    private function row(): ?string {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPT ) );
    }

    private function put( string $value ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            self::OPT,
            $value
        ) );
    }

    public function test_second_acquire_fails_while_held() {
        $token = AI4D_Topics_Lock::acquire();
        $this->assertNotEmpty( $token );
        $this->assertTrue( AI4D_Topics_Lock::held() );
        $this->assertNull( AI4D_Topics_Lock::acquire() );
        AI4D_Topics_Lock::release( $token );
        $this->assertFalse( AI4D_Topics_Lock::held() );
        $this->assertNull( $this->row() );
        $this->assertNotNull( AI4D_Topics_Lock::acquire() );
    }

    public function test_release_by_non_owner_does_nothing() {
        $token = AI4D_Topics_Lock::acquire();
        AI4D_Topics_Lock::release( 'someone-else' );
        $this->assertTrue( AI4D_Topics_Lock::held() );
        $this->assertStringStartsWith( $token . '|', (string) $this->row() );
    }

    public function test_expired_lock_can_be_taken_over() {
        $this->put( 'oldtoken|' . ( time() - 10 ) );
        $this->assertFalse( AI4D_Topics_Lock::held() );
        $new = AI4D_Topics_Lock::acquire();
        $this->assertNotNull( $new );
        $this->assertStringStartsWith( $new . '|', (string) $this->row() );
        AI4D_Topics_Lock::release( 'oldtoken' );
        $this->assertTrue( AI4D_Topics_Lock::held() );
        $this->assertStringStartsWith( $new . '|', (string) $this->row() );
    }

    public function test_acquire_is_atomic() {
        $this->put( 'other|' . ( time() + 300 ) );
        // WordPress is told the option does not exist: a get_option/add_option lock would win.
        wp_cache_delete( self::OPT, 'options' );
        $not = wp_cache_get( 'notoptions', 'options' );
        $not = is_array( $not ) ? $not : array();
        $not[ self::OPT ] = true;
        wp_cache_set( 'notoptions', $not, 'options' );

        $this->assertNull( AI4D_Topics_Lock::acquire() );
        $this->assertStringStartsWith( 'other|', (string) $this->row() );
    }
}
