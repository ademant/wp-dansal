<?php
/**
 * #184: the leaf classes declare their return types. Pinned here so a later
 * edit that drops one fails the suite.
 */

class TypeDeclarationsTest extends WP_UnitTestCase {

	private function return_type( $class, $method ) {
		$type = ( new ReflectionMethod( $class, $method ) )->getReturnType();
		return $type ? (string) $type : null;
	}

	public function test_secret_methods_declare_their_return_types() {
		$this->assertSame( 'string|false', $this->return_type( 'WPD_Secret', 'encrypt' ) );
		$this->assertSame( 'bool', $this->return_type( 'WPD_Secret', 'is_current' ) );
		$this->assertSame( 'string|false', $this->return_type( 'WPD_Secret', 'decrypt' ) );
	}

	public function test_vocab_methods_declare_their_return_types() {
		$this->assertSame( 'array', $this->return_type( 'WPD_Vocab', 'options' ) );
		$this->assertSame( 'string', $this->return_type( 'WPD_Vocab', 'sanitize' ) );
		$this->assertSame( 'void', $this->return_type( 'WPD_Vocab', 'flush' ) );
	}

	public function test_nominatim_methods_declare_their_return_types() {
		$this->assertSame( 'array|WP_Error', $this->return_type( 'WPD_Nominatim', 'search' ) );
		$this->assertSame( 'array|WP_Error', $this->return_type( 'WPD_Nominatim', 'reverse' ) );
		$this->assertSame( 'array', $this->return_type( 'WPD_Nominatim', 'normalize_place' ) );
	}

	public function test_api_client_contracts_are_declared() {
		$this->assertSame( 'array|WP_Error', $this->return_type( 'WPD_Api_Client', 'request' ) );
		$this->assertSame( 'array|null|WP_Error', $this->return_type( 'WPD_Api_Client', 'get_all_pages' ) );
		$this->assertSame( 'string|WP_Error', $this->return_type( 'WPD_Api_Client', 'get_session_token' ) );
		$this->assertSame( 'bool', $this->return_type( 'WPD_Api_Client', 'apikey_should_renew' ) );
		$this->assertSame( 'bool|WP_Error', $this->return_type( 'WPD_Api_Client', 'renew_apikey' ) );
		$this->assertSame( 'string|WP_Error', $this->return_type( 'WPD_Api_Client', 'fetch_tile' ) );
	}
}
