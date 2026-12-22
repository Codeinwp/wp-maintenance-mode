<?php
/**
 * Tests for the settings form save handler.
 */

/**
 * Test_Settings_Save.
 */
class Test_Settings_Save extends WP_UnitTestCase {

	/**
	 * Seeded settings, built once: defaults embed the current time.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $settings;

	/**
	 * Settings the frontend singleton held before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $cached_settings;

	public function set_up(): void {
		parent::set_up();

		$this->cached_settings = WP_Maintenance_Mode::get_instance()->get_plugin_settings();

		$this->settings = WP_Maintenance_Mode::get_instance()->default_settings();
		update_option( 'wpmm_settings', $this->settings );
		update_option( 'wpmm_new_look', '0' );
	}

	public function tear_down(): void {
		$this->cache_settings( $this->cached_settings );
		$_POST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Replace the settings the frontend singleton loaded, which the admin instance copies.
	 *
	 * @param array<string, mixed> $settings Unslashed settings.
	 */
	private function cache_settings( array $settings ): void {
		$property = new ReflectionProperty( 'WP_Maintenance_Mode', 'plugin_settings' );
		$property->setAccessible( true );
		$property->setValue( WP_Maintenance_Mode::get_instance(), $settings );
	}

	/**
	 * Run an admin request handler as an administrator.
	 *
	 * @param string               $method       WP_Maintenance_Mode_Admin method.
	 * @param string               $nonce_action Action the nonce is created for.
	 * @param array<string, mixed> $fields       Submitted fields besides the nonce.
	 * @return string The message the request ended with.
	 */
	private function run_handler( string $method, string $nonce_action, array $fields ): string {
		$admin = wpmm_test_boot_admin();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$_POST = array_merge( array( '_wpnonce' => wp_create_nonce( $nonce_action ) ), $fields );

		$redirect_catcher = function (): void {
			// the settings form handler ends with wp_safe_redirect() + exit
			throw new WPDieException( 'redirected' );
		};
		$die_handler      = function (): callable {
			return function ( $message ): void {
				throw new WPDieException( $message );
			};
		};
		add_filter( 'wp_redirect', $redirect_catcher );
		// outside of an AJAX request wp_send_json_*() ends with a bare die
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		ob_start();
		try {
			$admin->$method();
			$message = 'no response';
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		} finally {
			ob_end_clean();
			remove_filter( 'wp_redirect', $redirect_catcher );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
		}

		return $message;
	}

	/**
	 * Submit a settings tab form as an administrator.
	 *
	 * @param 'general'|'design'|'modules'|'bot'|'gdpr'     $tab    Settings tab slug.
	 * @param array{options?: string|array<string, mixed>} $fields Submitted fields besides nonce and tab.
	 * @return string The message the request ended with.
	 */
	private function save_settings( string $tab, array $fields ): string {
		return $this->run_handler( 'save_plugin_settings', 'tab-' . $tab, array_merge( array( 'tab' => $tab ), $fields ) );
	}

	/**
	 * @return array<string, array{0: 'general'|'design', 1: array{options?: string|array{general?: string, design?: string}}}>
	 */
	public function malformed_payloads(): array {
		return array(
			'options is a string'          => array( 'general', array( 'options' => 'status' ) ),
			'options is an empty string'   => array( 'general', array( 'options' => '' ) ),
			'options[general] is a string' => array( 'general', array( 'options' => array( 'general' => 'status' ) ) ),
			'options is missing'           => array( 'general', array() ),
			'design options is a string'   => array( 'design', array( 'options' => 'title' ) ),
			'options[design] is a string'  => array( 'design', array( 'options' => array( 'design' => 'title' ) ) ),
		);
	}

	/**
	 * @dataProvider malformed_payloads
	 *
	 * @param 'general'|'design'                                            $tab    Settings tab slug.
	 * @param array{options?: string|array{general?: string, design?: string}} $fields Submitted fields besides nonce and tab.
	 */
	public function test_malformed_payload_is_rejected_without_saving( string $tab, array $fields ): void {
		$message = $this->save_settings( $tab, $fields );

		$this->assertSame( 'The submitted settings are invalid.', $message );
		$this->assertSame( $this->settings, get_option( 'wpmm_settings' ) );
	}

	/**
	 * @return array<string, array{0: 'general'|'design'|'modules'|'bot', 1: string, 2: string|array<array-key, string|list<string>>}>
	 */
	public function malformed_fields(): array {
		return array(
			'heading_color is an array'        => array( 'design', 'heading_color', array( '#000000' ) ),
			'bg_custom is an array'            => array( 'design', 'bg_custom', array( 'https://example.org/bg.jpg' ) ),
			'backend_role is a string'         => array( 'general', 'backend_role', 'administrator' ),
			'frontend_role is a string'        => array( 'general', 'frontend_role', 'editor' ),
			'exclude is an array'              => array( 'general', 'exclude', array( 'feed' ) ),
			'redirection is an array'          => array( 'general', 'redirection', array( 'https://example.org' ) ),
			'countdown_details is a string'    => array( 'modules', 'countdown_details', '1' ),
			'countdown day is an array'        => array( 'modules', 'countdown_details', array( 'days' => array( '1' ), 'hours' => '1', 'minutes' => '0' ) ),
			'bot messages is a string'         => array( 'bot', 'messages', 'hello' ),
		);
	}

	/**
	 * Submit an otherwise complete form for the tab with one field of the wrong type.
	 *
	 * @dataProvider malformed_fields
	 *
	 * @param 'general'|'design'|'modules'|'bot'           $tab   Settings tab slug.
	 * @param string                                       $field Field name inside the tab.
	 * @param string|array<array-key, string|list<string>> $value Submitted value.
	 */
	public function test_malformed_field_is_rejected_without_saving( string $tab, string $field, $value ): void {
		// the stored general defaults keep exclude as a list, while the form posts a string
		$form           = 'general' === $tab ? array( 'status' => '0' ) : $this->settings[ $tab ];
		$form[ $field ] = $value;

		$message = $this->save_settings( $tab, array( 'options' => array( $tab => $form ) ) );

		$this->assertSame( 'The submitted settings are invalid.', $message );
		$this->assertSame( $this->settings, get_option( 'wpmm_settings' ) );
	}

	public function test_classic_modules_save_without_countdown_details_is_rejected(): void {
		$form = $this->settings['modules'];
		unset( $form['countdown_details'] );

		$message = $this->save_settings( 'modules', array( 'options' => array( 'modules' => $form ) ) );

		$this->assertSame( 'The submitted settings are invalid.', $message );
		$this->assertSame( $this->settings, get_option( 'wpmm_settings' ) );
	}

	public function test_new_look_modules_save_without_countdown_details_is_saved(): void {
		update_option( 'wpmm_new_look', '1' );
		$form = $this->settings['modules'];
		unset( $form['countdown_details'] );
		$form['ga_status'] = '1';

		$message = $this->save_settings( 'modules', array( 'options' => array( 'modules' => $form ) ) );

		$this->assertSame( 'redirected', $message );
		$this->assertSame( 1, get_option( 'wpmm_settings' )['modules']['ga_status'] );
	}

	public function test_general_form_save_stores_status(): void {
		$message = $this->save_settings( 'general', array( 'options' => array( 'general' => array( 'status' => '1' ) ) ) );

		$this->assertSame( 'redirected', $message );
		$this->assertSame( 1, get_option( 'wpmm_settings' )['general']['status'] );
	}

	/**
	 * Submit one HTML field of a tab, slashed the way WordPress slashes request data.
	 *
	 * @param 'design'|'gdpr' $tab   Settings tab slug.
	 * @param string          $field Field name inside the tab.
	 * @param string          $html  HTML as typed by the user.
	 * @return string The field value the settings screen loads after the save.
	 */
	private function save_and_reload_html( string $tab, string $field, string $html ): string {
		$form           = $this->settings[ $tab ];
		$form[ $field ] = $html;

		$message = $this->save_settings( $tab, array( 'options' => array( $tab => wp_slash( $form ) ) ) );
		$this->assertSame( 'redirected', $message );

		return wpmm_get_option( 'wpmm_settings' )[ $tab ][ $field ];
	}

	/**
	 * @return array<string, array{0: 'design'|'gdpr', 1: string, 2: string, 3: array<string, string>}>
	 */
	public function submitted_html(): array {
		$link            = "<a href='https://example.org/privacy' target='_blank'>Policy</a>";
		$link_attributes = array(
			'href'   => 'https://example.org/privacy',
			'target' => '_blank',
		);

		return array(
			'single-quoted image attributes' => array(
				'design',
				'text',
				"<img alt='Logo' src='https://example.org/logo.png'>",
				array(
					'alt' => 'Logo',
					'src' => 'https://example.org/logo.png',
				),
			),
			'single-quoted style'            => array(
				'design',
				'text',
				"<p style='color: #333;max-width: 600px'>Back soon</p>",
				array( 'style' => 'color: #333;max-width: 600px' ),
			),
			'quoted font name'               => array(
				'design',
				'text',
				'<p style="font-family: \'Open Sans\', serif;color: #333">Back soon</p>',
				array( 'style' => "font-family: 'Open Sans', serif;color: #333" ),
			),
			'contact form tail link'         => array( 'gdpr', 'contact_form_tail', $link, $link_attributes ),
			'subscribe form tail link'       => array( 'gdpr', 'subscribe_form_tail', $link, $link_attributes ),
		);
	}

	/**
	 * Compare parsed attributes: quote style, encoding and order depend on the core version.
	 *
	 * @param array<string, string> $expected Attribute values by name.
	 * @param string                $html     HTML whose first tag is checked.
	 */
	private function assert_first_tag_attributes( array $expected, string $html ): void {
		$tag = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tag->next_tag(), $html );

		foreach ( $expected as $name => $value ) {
			$this->assertSame( $value, $tag->get_attribute( $name ), $html );
		}
	}

	/**
	 * @dataProvider submitted_html
	 *
	 * @param 'design'|'gdpr'       $tab        Settings tab slug.
	 * @param string                $field      Field name inside the tab.
	 * @param string                $html       HTML as typed by the user.
	 * @param array<string, string> $attributes Attributes expected after every save.
	 */
	public function test_html_attributes_survive_repeated_saves( string $tab, string $field, string $html, array $attributes ): void {
		$first_save = $this->save_and_reload_html( $tab, $field, $html );
		$this->assert_first_tag_attributes( $attributes, $first_save );
		$this->assert_first_tag_attributes( $attributes, $this->save_and_reload_html( $tab, $field, $first_save ) );
	}

	public function test_backslash_in_quoted_attribute_survives_repeated_saves(): void {
		$expected = array( 'title' => 'C:\dir' );

		$first_save = $this->save_and_reload_html( 'design', 'text', "<p title='C:\dir'>C:\dir</p>" );
		$this->assert_first_tag_attributes( $expected, $first_save );
		$this->assertStringContainsString( '>C:\dir</p>', $first_save );

		$second_save = $this->save_and_reload_html( 'design', 'text', $first_save );
		$this->assert_first_tag_attributes( $expected, $second_save );
		$this->assertStringContainsString( '>C:\dir</p>', $second_save );
	}

	/**
	 * Store settings with backslashes the way the settings form does, and load them.
	 */
	private function seed_backslash_settings(): void {
		$this->settings['design']['text']             = '<p>C:\dir</p>';
		$this->settings['design']['other_custom_css'] = 'a:before { content: "\201C"; }';
		$this->settings['gdpr']['contact_form_tail']  = '<p>D:\dir</p>';
		update_option( 'wpmm_settings', wp_slash( $this->settings ) );
		$this->cache_settings( $this->settings );
	}

	private function assert_backslashes_kept(): void {
		$saved = wpmm_get_option( 'wpmm_settings' );

		$this->assertSame( '<p>C:\dir</p>', $saved['design']['text'] );
		$this->assertSame( 'a:before { content: "\201C"; }', $saved['design']['other_custom_css'] );
		$this->assertSame( '<p>D:\dir</p>', $saved['gdpr']['contact_form_tail'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	public function settings_writers(): array {
		return array(
			'another tab is saved'      => array( 'save_plugin_settings', 'tab-general', array( 'tab' => 'general', 'options' => array( 'general' => array( 'status' => '0' ) ) ) ),
			'another tab is reset'      => array( 'reset_plugin_settings', 'tab-general', array( 'tab' => 'general' ) ),
			'a page is selected'        => array( 'select_page', 'tab-design', array( 'page_id' => '0' ) ),
			'a template is inserted'    => array( 'insert_template', 'tab-design', array( 'source' => 'tab-design', 'template_slug' => 'coming-soon-1', 'category' => 'coming-soon' ) ),
			'a category is switched to' => array( 'change_template_category', 'tab-design', array( 'category' => 'maintenance' ) ),
		);
	}

	/**
	 * @dataProvider settings_writers
	 *
	 * @param string               $method       WP_Maintenance_Mode_Admin method.
	 * @param string               $nonce_action Action the nonce is created for.
	 * @param array<string, mixed> $fields       Submitted fields besides the nonce.
	 */
	public function test_stored_backslashes_survive_when( string $method, string $nonce_action, array $fields ): void {
		$this->seed_backslash_settings();

		$this->run_handler( $method, $nonce_action, $fields );

		$this->assert_backslashes_kept();
	}

	public function test_stored_backslashes_survive_the_set_mode_ability(): void {
		$this->seed_backslash_settings();

		$result = WP_Maintenance_Mode_Abilities::set_mode( array( 'bypass_bots' => true ) );

		$this->assertSame( array( 'bypass_bots' ), $result['changed'] );
		$this->assertSame( 1, wpmm_get_option( 'wpmm_settings' )['general']['bypass_bots'] );
		$this->assert_backslashes_kept();
	}

	public function test_stored_backslashes_survive_opening_the_settings_screen(): void {
		$this->settings['design']['template_category'] = null;
		$this->seed_backslash_settings();
		update_option( 'wpmm_new_look', '1' );
		update_option( 'wpmm_fresh_install', '0' );
		// skips the Otter notice, which needs SDK functions the suite does not load
		update_option( 'active_plugins', array( 'otter-blocks/otter-blocks.php' ) );
		$admin            = wpmm_test_boot_admin();
		$previous_title   = $GLOBALS['title'] ?? null;
		$GLOBALS['title'] = 'LightStart';

		ob_start();
		try {
			$admin->display_plugin_settings();
		} finally {
			ob_end_clean();
			$GLOBALS['title'] = $previous_title;
		}

		$this->assertSame( 'all', wpmm_get_option( 'wpmm_settings' )['design']['template_category'] );
		$this->assert_backslashes_kept();
	}
}
