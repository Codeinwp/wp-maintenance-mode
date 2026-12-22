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

	public function set_up(): void {
		parent::set_up();

		$this->settings = WP_Maintenance_Mode::get_instance()->default_settings();
		update_option( 'wpmm_settings', $this->settings );
		update_option( 'wpmm_new_look', '0' );
	}

	public function tear_down(): void {
		$_POST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Submit a settings tab form as an administrator.
	 *
	 * @param 'general'|'design'|'modules'|'bot'|'gdpr'     $tab    Settings tab slug.
	 * @param array{options?: string|array<string, mixed>} $fields Submitted fields besides nonce and tab.
	 * @return string The message the request ended with.
	 */
	private function save_settings( string $tab, array $fields ): string {
		$admin = wpmm_test_boot_admin();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$_POST = array_merge(
			array(
				'_wpnonce' => wp_create_nonce( 'tab-' . $tab ),
				'tab'      => $tab,
			),
			$fields
		);

		$redirect_catcher = function (): void {
			// the handler ends with wp_safe_redirect() + exit
			throw new WPDieException( 'redirected' );
		};
		add_filter( 'wp_redirect', $redirect_catcher );

		try {
			$admin->save_plugin_settings();
			$message = 'no response';
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $redirect_catcher );
		}

		return $message;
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

	public function test_backslashes_in_html_survive_saving(): void {
		$html = '<p>C:\dir</p>';

		$this->assertSame( $html, $this->save_and_reload_html( 'design', 'text', $html ) );
	}
}
