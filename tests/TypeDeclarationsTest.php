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
}
