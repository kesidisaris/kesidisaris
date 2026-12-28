<?php
/**
 * Plugin Name: Stepcraft Agent Ready
 * Description: WebMCP tools, a public read-only MCP server and server card, Content Signals, real 404s, Markdown homepage and an About link.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

defined( 'ABSPATH' ) || exit;

const SCAR_VERSION    = '1.0.0';
const SCAR_SIGNAL     = 'search=yes, ai-input=yes, ai-train=no';
const SCAR_ABOUT_PATH = '/stepcraft-cnc-greece/';

/* Real 404s: stop Rank Math from redirecting missing URLs to the homepage. */
register_activation_hook(
	__FILE__,
	function () {
		$options = get_option( 'rank-math-options-general' );
		if ( is_array( $options ) ) {
			$options['redirections_fallback'] = 'default';
			update_option( 'rank-math-options-general', $options );
		}
	}
);

/* Content Signals in the virtual robots.txt. */
add_filter(
	'robots_txt',
	function ( $output ) {
		if ( false !== stripos( $output, 'Content-Signal:' ) ) {
			return $output;
		}
		$line  = 'Content-Signal: ' . SCAR_SIGNAL;
		$count = 0;
		$new   = preg_replace( '/^User-agent:\s*\*[ \t]*\r?$/mi', "$0\n" . $line, $output, 1, $count );
		return $count ? $new : "User-agent: *\n" . $line . "\nAllow: /\n\n" . $output;
	},
	999
);

/* Server card and /about. */
add_action(
	'parse_request',
	function () {
		$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
		$base = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$path = rtrim( substr( $path, strlen( $base ) ), '/' );

		if ( '/about' === $path ) {
			wp_safe_redirect( home_url( SCAR_ABOUT_PATH ), 301 );
			exit;
		}
		if ( '/.well-known/mcp/server-card.json' !== $path ) {
			return;
		}

		$endpoint = rest_url( 'stepcraft/v1/mcp' );
		$info     = array(
			'name'    => 'stepcraft-greece',
			'title'   => get_bloginfo( 'name' ),
			'version' => SCAR_VERSION,
		);
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: public, max-age=3600' );
		echo wp_json_encode(
			array(
				'$schema'         => 'https://static.modelcontextprotocol.io/schemas/mcp-server-card/v1.json',
				'version'         => '1.0',
				'protocolVersion' => '2025-06-18',
				'name'            => $info['name'],
				'serverInfo'      => $info,
				'description'     => 'Product search and contact details for the Stepcraft CNC dealer in Greece and Cyprus.',
				'endpoint'        => $endpoint,
				'transport'       => array(
					'type'     => 'streamable-http',
					'endpoint' => (string) wp_parse_url( $endpoint, PHP_URL_PATH ),
				),
				'capabilities'    => array( 'tools' => new stdClass() ),
				'authentication'  => array( 'required' => false ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		exit;
	},
	0
);

/* Tools shared by the MCP server and WebMCP. */
function scar_tools() {
	return array(
		array(
			'name'        => 'search_products',
			'description' => 'Search Stepcraft CNC machines, cutting tools and accessories. Returns names, prices and product page URLs.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'query' => array(
						'type'        => 'string',
						'description' => 'Search terms, for example "D.600" or "spindle".',
					),
				),
				'required'   => array( 'query' ),
			),
		),
		array(
			'name'        => 'get_contact_info',
			'description' => 'Get the address, phone numbers and email of the Stepcraft dealer for Greece and Cyprus.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => new stdClass(),
			),
		),
	);
}

function scar_call_tool( $name, $args ) {
	if ( 'get_contact_info' === $name ) {
		return array(
			'company' => 'CNCshop.gr - Stepcraft Greece',
			'address' => 'Κομνηνών 44, 57013 Ωραιόκαστρο, Θεσσαλονίκη',
			'phones'  => array( '+30 23140 29913', '+30 6984 194594' ),
			'email'   => 'info@cncshop.gr',
			'contact' => home_url( '/contact-us/' ),
		);
	}

	$query = isset( $args['query'] ) && is_string( $args['query'] ) ? sanitize_text_field( $args['query'] ) : '';
	if ( '' === $query ) {
		return new WP_Error( 'scar_query', 'The "query" argument is required.' );
	}
	$request = new WP_REST_Request( 'GET', '/wc/store/v1/products' );
	$request->set_query_params(
		array(
			'search'   => $query,
			'per_page' => 10,
		)
	);
	$response = rest_do_request( $request );
	if ( $response->is_error() ) {
		return new WP_Error( 'scar_search', 'Product search is unavailable.' );
	}

	$products = array();
	foreach ( json_decode( wp_json_encode( $response->get_data() ), true ) as $item ) {
		$prices     = $item['prices'] ?? array();
		$products[] = array(
			'name'     => html_entity_decode( $item['name'], ENT_QUOTES, 'UTF-8' ),
			'url'      => $item['permalink'],
			'price'    => isset( $prices['price'] ) ? $prices['price'] / pow( 10, $prices['currency_minor_unit'] ) : null,
			'currency' => $prices['currency_code'] ?? null,
			'in_stock' => $item['is_in_stock'] ?? null,
		);
	}
	return array( 'products' => $products );
}

/* Public, read-only, stateless MCP server (Streamable HTTP, JSON responses). */
function scar_mcp( WP_REST_Request $request ) {
	$message = $request->get_json_params();
	$method  = is_array( $message ) ? ( $message['method'] ?? '' ) : '';
	$id      = is_array( $message ) ? ( $message['id'] ?? null ) : null;
	$params  = is_array( $message ) && is_array( $message['params'] ?? null ) ? $message['params'] : array();

	if ( null === $id && 0 === strpos( (string) $method, 'notifications/' ) ) {
		return new WP_REST_Response( null, 202 );
	}

	$error = null;
	switch ( $method ) {
		case 'initialize':
			$supported = array( '2025-03-26', '2025-06-18' );
			$wanted    = $params['protocolVersion'] ?? '';
			$result    = array(
				'protocolVersion' => in_array( $wanted, $supported, true ) ? $wanted : '2025-06-18',
				'capabilities'    => array( 'tools' => new stdClass() ),
				'serverInfo'      => array(
					'name'    => 'stepcraft-greece',
					'version' => SCAR_VERSION,
				),
			);
			break;
		case 'ping':
			$result = new stdClass();
			break;
		case 'tools/list':
			$result = array( 'tools' => scar_tools() );
			break;
		case 'tools/call':
			$name = $params['name'] ?? '';
			if ( ! in_array( $name, array_column( scar_tools(), 'name' ), true ) ) {
				$error = array(
					'code'    => -32602,
					'message' => 'Unknown tool',
				);
				break;
			}
			$output = scar_call_tool( $name, (array) ( $params['arguments'] ?? array() ) );
			$failed = is_wp_error( $output );
			$result = array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $failed ? $output->get_error_message() : wp_json_encode( $output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
					),
				),
				'isError' => $failed,
			);
			break;
		default:
			$error = array(
				'code'    => -32601,
				'message' => 'Method not found',
			);
	}

	$body = array(
		'jsonrpc' => '2.0',
		'id'      => $id,
	);
	if ( $error ) {
		$body['error'] = $error;
	} else {
		$body['result'] = $result;
	}
	return new WP_REST_Response( $body, 200 );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'stepcraft/v1',
			'/mcp',
			array(
				'methods'             => 'POST',
				'callback'            => 'scar_mcp',
				'permission_callback' => '__return_true',
			)
		);
	}
);

/* Markdown homepage for Accept: text/markdown. Serves /llms.txt when present. */
add_action(
	'template_redirect',
	function () {
		if ( ! is_front_page() ) {
			return;
		}
		header( 'Vary: Accept', false );

		$accept = strtolower( $_SERVER['HTTP_ACCEPT'] ?? '' );
		if ( ! preg_match( '#text/markdown(?![^,]*;\s*q=0(\.0*)?\s*(,|;|$))#', $accept ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'markdown response' );

		$file     = ABSPATH . 'llms.txt';
		$markdown = is_readable( $file )
			? file_get_contents( $file )
			: '# ' . get_bloginfo( 'name' ) . "\n\n> " . get_bloginfo( 'description' ) . "\n\n- [" . home_url( '/' ) . '](' . home_url( '/' ) . ")\n";

		status_header( 200 );
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		echo $markdown; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text response.
		exit;
	},
	0
);

/* About link and WebMCP tool registration. */
add_action(
	'wp_footer',
	function () {
		if ( is_front_page() ) {
			printf(
				'<p style="text-align:center;margin:0;padding:8px"><a href="%s">Σχετικά με εμάς (About)</a></p>',
				esc_url( home_url( '/about/' ) )
			);
		}

		$config = array(
			'tools'    => scar_tools(),
			'endpoint' => rest_url( 'stepcraft/v1/mcp' ),
		);
		?>
<script data-no-optimize="1" data-no-defer="1">
(function (config) {
	var context = document.modelContext || navigator.modelContext;
	if (!context || !context.registerTool) return;
	config.tools.forEach(function (tool) {
		tool.execute = function (args) {
			return fetch(config.endpoint, {
				method: 'POST',
				credentials: 'omit',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: tool.name, arguments: args || {} } })
			}).then(function (r) { return r.json(); }).then(function (r) { return r.result; });
		};
		try {
			Promise.resolve(context.registerTool(tool)).catch(function () {});
		} catch (e) {}
	});
})(<?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ); ?>);
</script>
		<?php
	},
	99
);
