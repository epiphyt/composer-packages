<?php
declare(strict_types = 1);

namespace epiphyt\Composer_Packages\action;

use epiphyt\Composer_Packages\api\Packages_Controller;
use epiphyt\Composer_Packages\data\Composer;
use epiphyt\Composer_Packages\data\Package;

/**
 * Request action functionality.
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Composer_Packages
 */
final class Request {
	/**
	 * Initialize functions.
	 */
	public static function init(): void {
		\add_action( 'init', [ self::class, 'process' ], 100 );
	}
	
	/**
	 * Get URL parts of home URL.
	 * 
	 * @return	array{scheme: string, host: string, port: int<0, 65535>, user: string, pass: string, path: string, query: string, fragment: string} URL parts
	 */
	private static function get_home_url_parts(): array {
		$home_url_parts = \wp_parse_url( \home_url() );
		
		if ( $home_url_parts === false ) {
			$home_url_parts = [];
		}
		
		$home_url_parts = \wp_parse_args(
			$home_url_parts,
			[
				'fragment' => '',
				'host' => '',
				'pass' => '',
				'path' => '/',
				'port' => 0,
				'query' => '',
				'scheme' => '',
				'user' => '',
			]
		);
		
		return $home_url_parts; // @phpstan-ignore return.type
	}
	
	/**
	 * Get the path of the current request without any query arguments.
	 * 
	 * @since	1.2.0
	 * 
	 * @return	string Request path
	 */
	private static function get_request_path(): string {
		$request_uri = \wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		
		if ( ! \is_string( $request_uri ) ) {
			return '/';
		}
		
		if ( \str_contains( $request_uri, '?' ) ) {
			$request_uri = \substr( $request_uri, 0, \strpos( $request_uri, '?' ) ); // @phpstan-ignore argument.type
		}
		
		return $request_uri;
	}
	
	/**
	 * Get a JSON response.
	 * 
	 * @param	mixed	$data Data to return as JSON
	 * @return	string JSON response string
	 */
	private static function get_response( mixed $data ): string {
		return \wp_json_encode( $data, \JSON_PRETTY_PRINT ) ?: '{}';
	}
	
	/**
	 * Check, whether the user is authenticated to download.
	 * 
	 * @return	bool Whether the user is authenticated
	 */
	private static function is_authenticated(): bool {
		$user = \sanitize_text_field( \wp_unslash( $_SERVER['PHP_AUTH_USER'] ?? '' ) );
		$password = \sanitize_text_field( \wp_unslash( $_SERVER['PHP_AUTH_PW'] ?? '' ) );
		
		/**
		 * Filter whether to bypass the builtin authentication.
		 * 
		 * @param	bool	$bypass Whether to bypass the authentication
		 * @param	string	$user HTTP auth username
		 * @param	string	$password HTTP auth password
		 */
		$bypass = (bool) \apply_filters( 'composer_packages_authentication_bypass', false, $user, $password );
		
		if ( $bypass ) {
			return $bypass;
		}
		
		return Authentication::is_authenticated( $user, $password );
	}
	
	/**
	 * Check whether the current request is a request to the package REST API route.
	 * 
	 * Since this check runs on 'init', the REST_REQUEST constant isn’t defined yet
	 * and the route needs to be recognized by its URL. Only this exact route is
	 * allowed to pass through, any other request – including any other REST API
	 * route – is still processed by this class.
	 * 
	 * @since	1.2.0
	 * 
	 * @return	bool Whether the current request is a request to the package REST API route
	 */
	private static function is_package_api_request(): bool {
		if ( \wp_is_serving_rest_request() ) {
			return true;
		}
		
		$request_method = \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		
		if ( $request_method !== 'POST' ) {
			return false;
		}
		
		$route = Packages_Controller::REST_NAMESPACE . '/' . Packages_Controller::REST_BASE;
		
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		// requests without pretty permalinks
		if ( ! empty( $_GET['rest_route'] ) && \is_string( $_GET['rest_route'] ) ) {
			return \trim( \sanitize_text_field( \wp_unslash( $_GET['rest_route'] ) ), '/' ) === $route;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		
		// requests with pretty permalinks
		$home_url_parts = self::get_home_url_parts();
		$rest_path = \trailingslashit( $home_url_parts['path'] ) . \trailingslashit( \rest_get_url_prefix() ) . $route;
		
		return \untrailingslashit( self::get_request_path() ) === \untrailingslashit( $rest_path );
	}
	
	/**
	 * Process request.
	 */
	public static function process(): void {
		if ( \is_admin() || \is_login() || \wp_doing_ajax() || \wp_doing_cron() || self::is_package_api_request() ) {
			return;
		}
		
		\header( 'Content-Type: application/json; charset=UTF-8' );
		
		$home_url_parts = self::get_home_url_parts();
		$home_url_parts['path'] = \trailingslashit( $home_url_parts['path'] );
		$request_uri = self::get_request_path();
		
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.NonceVerification.Recommended
		if ( $request_uri === $home_url_parts['path'] . 'packages.json' ) {
			echo self::get_response( Composer::get_packages() );
			exit;
		}
		
		if ( ! empty( $_GET['name'] ) && ! empty( $_GET['version'] ) ) {
			$package = \sanitize_text_field( \wp_unslash( $_GET['name'] ) );
			$version = \sanitize_text_field( \wp_unslash( $_GET['version'] ) );
			
			if ( self::requires_authentication( $package, $version ) && ! self::is_authenticated() ) {
				\http_response_code( 401 );
				echo self::get_response( [
					'code' => 'invalid_auth',
					'message' => \__( 'Please provide a valid basic auth file via auth.json, using your email address as the username, and your license key as the password.', 'composer-packages' ),
				] );
				exit;
			}
			
			if ( ! Package::get( $package, $version ) ) {
				\http_response_code( 404 );
				echo self::get_response( [
					'code' => 'file_not_found',
					'message' => \__( 'The requested file could not be found. Please verify that the product in this version exists.', 'composer-packages' ),
				] );
			}
			exit;
		}
		
		if ( $request_uri === $home_url_parts['path'] ) {
			echo self::get_response( [
				'name' => \__( 'Epiphyt Packages API', 'composer-packages' ),
			] );
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
	
	/**
	 * Check, whether the current request requires authentication.
	 * 
	 * @param	string	$package Package name
	 * @param	string	$version Package version
	 * @return	bool Whether authentication is required
	 */
	private static function requires_authentication( string $package, string $version ): bool {
		$data = Package::get_data( $package, $version );
		
		/**
		 * Filter whether authentication is required.
		 * 
		 * @since	1.1.0 Added parameters $name and $version
		 * 
		 * @param	bool	$authentication_required Wether authentication is required
		 * @param	string	$package Package name
		 * @param	string	$version Package version
		 */
		return (bool) \apply_filters( 'composer_packages_authentication_required', $data['authentication_required'] ?? true, $package, $version );
	}
}
