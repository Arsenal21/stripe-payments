<?php
/**
 * The [asp_show_all_products] shortcode: the search box, the "Clear search" link, the sorting and the template.
 * The shortcode reads the request ($_GET and REQUEST_URI); each test sets them and tearDown() restores them.
 */
class Test_All_Products_Shortcode extends WP_UnitTestCase {

	private $saved_get;
	private $saved_request_uri;

	public function set_up() {
		parent::set_up();
		$this->saved_get         = $_GET;
		$this->saved_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
	}

	public function tear_down() {
		$_GET = $this->saved_get;
		if ( null === $this->saved_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->saved_request_uri;
		}
		parent::tear_down();
	}

	/**
	 * Shows the shortcode for a request to the given URL (the query string is also put in $_GET, as PHP does).
	 */
	private function show_for_request( $url, $shortcode = '[asp_show_all_products]' ) {
		$_SERVER['REQUEST_URI'] = $url;
		$_GET                   = array();
		$query                  = (string) wp_parse_url( $url, PHP_URL_QUERY );
		parse_str( $query, $_GET );
		return do_shortcode( $shortcode );
	}

	/**
	 * Parses the output into a DOM, the way a browser reads it.
	 */
	private function parse_html( $html ) {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $dom;
	}

	/**
	 * Fails if an element of the output has an event handler attribute (on...) or autofocus.
	 */
	private function assert_no_injected_attributes( $html ) {
		$xpath = new DOMXPath( $this->parse_html( $html ) );
		foreach ( $xpath->query( '//*' ) as $element ) {
			foreach ( $element->attributes as $attribute ) {
				$name = strtolower( $attribute->nodeName );
				$this->assertFalse(
					0 === strpos( $name, 'on' ) || 'autofocus' === $name,
					"An attribute was injected into <{$element->nodeName}>: {$name}=\"{$attribute->nodeValue}\". Output: {$html}"
				);
			}
		}
	}

	/**
	 * The href of the "Clear search" link (as the browser reads it, entities decoded).
	 */
	private function clear_search_href( $html ) {
		$xpath = new DOMXPath( $this->parse_html( $html ) );
		$links = $xpath->query( '//div[contains(@class, "wp-asp-search-res-text")]/a' );
		$this->assertSame( 1, $links->length, 'The "Clear search" link is missing. Output: ' . $html );
		return $links->item( 0 )->getAttribute( 'href' );
	}

	/**
	 * The value of the search field (as the browser reads it).
	 */
	private function search_field_value( $html ) {
		$xpath  = new DOMXPath( $this->parse_html( $html ) );
		$inputs = $xpath->query( '//input[@name="asp_search"]' );
		$this->assertSame( 1, $inputs->length, 'The search field is missing. Output: ' . $html );
		return $inputs->item( 0 )->getAttribute( 'value' );
	}

	/**
	 * The security report of November 2026 (fixed after 2.1.6): the exact request from the report.
	 * A query parameter named _%search_result_text%_ was kept in the "Clear search" URL, then the template loop replaced it with
	 * the search text, whose double quote closed the href and added autofocus and onfocus to the link (reflected XSS).
	 */
	public function test_the_reported_xss_request_does_not_inject_attributes() {
		$output = $this->show_for_request( '/products/?asp_search=x+autofocus+onfocus%3D%28window.__qa_marker%3D1%29+data-x%3D&_%25search_result_text%25_=1' );

		$this->assertStringContainsString( 'Nothing found for', $output, 'The search result text is missing (the test did not reach the search box).' );
		$this->assert_no_injected_attributes( $output );
		$this->assertStringNotContainsString( 'search_result_text', $this->clear_search_href( $output ), 'The placeholder in the parameter name was kept in the "Clear search" URL.' );
		$this->assertStringNotContainsString( 'Nothing found', $this->clear_search_href( $output ) );
	}

	/**
	 * Every placeholder of the template, sent as a parameter name: none of them may end up in a link.
	 */
	public function test_placeholders_in_parameter_names_are_not_kept_in_the_links() {
		$placeholders = array( 'search_result_text', 'search_term', 'clear_search_button', 'search_box', 'products_list', 'pagination', 'pagination_items' );
		$query        = 'asp_search=x+autofocus+onfocus%3Dalert%281%29+y%3D';
		foreach ( $placeholders as $placeholder ) {
			$query .= '&_%25' . $placeholder . '%25_=1';
		}

		$output = $this->show_for_request( '/products/?' . $query );

		$this->assert_no_injected_attributes( $output );
		$this->assertSame( '/products/', $this->clear_search_href( $output ) );
	}

	/**
	 * A search term with a double quote and placeholders is shown as text: it doesn't close an attribute and the placeholders aren't replaced.
	 */
	public function test_the_search_term_is_shown_as_text() {
		$term   = '" onmouseover=alert(1) x=" _%clear_search_url%_ _%search_term%_';
		$output = $this->show_for_request( '/products/?asp_search=' . rawurlencode( $term ) );

		$this->assert_no_injected_attributes( $output );
		$this->assertSame( $term, $this->search_field_value( $output ), 'The search field does not show the search term as entered.' );
		$this->assertStringContainsString( 'Nothing found for &quot;' . esc_html( $term ) . '&quot;.', $output, 'The search result text is not escaped as expected.' );
	}

	/**
	 * The search finds a product: the product is listed with "Search results for".
	 */
	public function test_a_search_lists_the_matching_product() {
		ASP_Test_Factory::create_product( '15', array(), 'Searchable Ebook' );

		$output = $this->show_for_request( '/products/?asp_search=Searchable' );

		$this->assertStringContainsString( 'Searchable Ebook', $output );
		$this->assertStringContainsString( 'Search results for &quot;Searchable&quot;.', $output );
	}

	/**
	 * The "Clear search" link keeps the other parameters of the page (for example the sorting or a language) and removes the search and the page number.
	 */
	public function test_the_clear_search_link_keeps_the_other_parameters() {
		$output = $this->show_for_request( '/products/?asp_search=book&asp_page=2&asp-sortby=title-asc&lang=fr' );

		$this->assertSame( '/products/?asp-sortby=title-asc&lang=fr', $this->clear_search_href( $output ) );
	}

	/**
	 * The pagination links keep the search and use their own page number.
	 */
	public function test_the_pagination_links_keep_the_search() {
		ASP_Test_Factory::create_product( '10', array(), 'Paged Product 1' );
		ASP_Test_Factory::create_product( '10', array(), 'Paged Product 2' );

		$output = $this->show_for_request( '/products/?asp_search=Paged&asp_page=1&_%25search_term%25_=1', '[asp_show_all_products items_per_page="1"]' );

		$xpath = new DOMXPath( $this->parse_html( $output ) );
		$links = $xpath->query( '//div[contains(@class, "wp-asp-pagination")]//a' );
		$this->assertSame( 1, $links->length, 'The link to page 2 is missing. Output: ' . $output );
		$this->assertSame( '/products/?asp_search=Paged&asp_page=2', $links->item( 0 )->getAttribute( 'href' ) );
	}

	/**
	 * Only the options of the sort dropdown are passed to WP_Query; anything else uses the shortcode's sorting.
	 */
	public function test_only_the_sort_options_are_accepted() {
		ASP_Test_Factory::create_product( '10', array(), 'Sorted Product' );

		$this->assertSame( array( 'title', 'asc' ), $this->query_sorting( '/products/?asp-sortby=title-asc' ) );
		$this->assertSame( array( 'price', 'desc' ), $this->query_sorting( '/products/?asp-sortby=price-desc' ) );
		$this->assertSame( array( 'id', 'asc' ), $this->query_sorting( '/products/?asp-sortby=id' ), 'Without a direction, the sorting is ascending.' );
		$this->assertSame( array( 'none', 'DESC' ), $this->query_sorting( '/products/?asp-sortby=post_content-asc' ), 'An unknown field was passed to WP_Query.' );
		$this->assertSame( array( 'none', 'DESC' ), $this->query_sorting( '/products/?asp-sortby=title-sideways' ), 'An unknown direction was passed to WP_Query.' );
	}

	/**
	 * The orderby and order that the shortcode passes to WP_Query for the request.
	 */
	private function query_sorting( $url ) {
		$sorting  = null;
		$callback = function ( $query ) use ( &$sorting ) {
			if ( 'asp-products' === $query->get( 'post_type' ) ) {
				$sorting = array( $query->get( 'orderby' ), $query->get( 'order' ) );
			}
		};
		add_action( 'pre_get_posts', $callback );
		$this->show_for_request( $url );
		remove_action( 'pre_get_posts', $callback );
		$this->assertNotNull( $sorting, 'The products query did not run.' );
		return $sorting;
	}

	/**
	 * An array in the search or the sort parameter (asp_search[]=x) doesn't cause a PHP error.
	 */
	public function test_array_parameters_do_not_cause_an_error() {
		ASP_Test_Factory::create_product( '10', array(), 'Array Param Product' );

		$output = $this->show_for_request( '/products/?asp_search[]=x&asp-sortby[]=title-asc' );

		$this->assertStringContainsString( 'Array Param Product', $output );
	}

	/**
	 * Fixed after 2.1.6: the template was loaded with include_once, so a second shortcode in the same request showed an empty list.
	 */
	public function test_the_shortcode_works_twice_in_one_request() {
		ASP_Test_Factory::create_product( '10', array(), 'Twice Listed Product' );

		$this->assertStringContainsString( 'Twice Listed Product', $this->show_for_request( '/products/' ) );
		$this->assertStringContainsString( 'Twice Listed Product', $this->show_for_request( '/products/' ) );
	}
}
