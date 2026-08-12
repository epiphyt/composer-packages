<?php
declare(strict_types = 1);

namespace epiphyt\Composer_Packages\api;

use epiphyt\Composer_Packages\data\Package;
use epiphyt\Composer_Packages\data\Product;
use epiphyt\Composer_Packages\Plugin;
use epiphyt\Composer_Packages\Post_Type;

/**
 * Packages REST API controller.
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Composer_Packages
 * 
 * @since	1.2.0
 */
final class Packages_Controller extends \WP_REST_Controller {
	public const REST_BASE = 'packages';
	public const REST_NAMESPACE = 'composer-packages/v1';
	
	/**
	 * Packages controller constructor.
	 */
	public function __construct() {
		$this->namespace = self::REST_NAMESPACE;
		$this->rest_base = self::REST_BASE;
	}
	
	/**
	 * Initialize functions.
	 */
	public static function init(): void {
		\add_action( 'rest_api_init', [ self::class, 'register_rest_routes' ] );
		\add_filter( 'rest_pre_dispatch', [ self::class, 'check_request_size' ], 10, 3 );
	}
	
	/**
	 * Check whether the request body exceeded the maximum upload file size.
	 * 
	 * PHP discards the complete request body if it exceeds post_max_size, which
	 * would otherwise surface as a misleading error about missing parameters.
	 * 
	 * @phpstan-param	\WP_REST_Request<array<string, mixed>>	$request
	 * 
	 * @param	mixed				$result Response to replace the requested version with
	 * @param	\WP_REST_Server		$server Server instance
	 * @param	\WP_REST_Request	$request Request used to generate the response
	 * @return	mixed Response to replace the requested version with
	 */
	public static function check_request_size( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
		if ( $result !== null || $request->get_route() !== '/' . self::REST_NAMESPACE . '/' . self::REST_BASE ) {
			return $result;
		}
		
		$content_length = (int) \sanitize_text_field( \wp_unslash( $_SERVER['CONTENT_LENGTH'] ?? '0' ) );
		$maximum_size = \wp_max_upload_size();
		
		// an empty body next to a request body size means PHP discarded everything
		if (
			$content_length > $maximum_size
			&& empty( $request->get_body() )
			&& empty( $request->get_body_params() )
			&& empty( $request->get_file_params() )
		) {
			return new \WP_Error(
				'composer_packages_invalid_file',
				\sprintf(
					/* translators: maximum upload file size */
					\__( 'The request exceeds the maximum upload file size of %s and has been discarded by the server.', 'composer-packages' ),
					\size_format( $maximum_size ) ?: '0 B'
				),
				[ 'status' => 413 ]
			);
		}
		
		return $result;
	}
	
	/**
	 * Create or update a package.
	 * 
	 * @phpstan-param	\WP_REST_Request<array<string, mixed>>	$request
	 * 
	 * @param	\WP_REST_Request	$request Request instance
	 * @return	\WP_REST_Response|\WP_Error Response instance, WP_Error on failure
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error { // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
		$name = Plugin::mixed_to_string( $request->get_param( 'name' ) );
		$version = Plugin::mixed_to_string( $request->get_param( 'version' ) );
		$authentication_required = (bool) $request->get_param( 'authentication_required' );
		$is_new = Package::get_post_id( $name, $version ) === 0;
		$files = $request->get_file_params();
		
		// store the file first to not create a package pointing to a missing file
		if ( ! empty( $files['file'] ) && \is_array( $files['file'] ) ) {
			$stored_file = Package::store_file( $files['file'], $name, $version );
			
			if ( $stored_file instanceof \WP_Error ) {
				return $stored_file;
			}
		}
		
		$post_id = Package::save( $name, $version, $authentication_required );
		
		if ( $post_id instanceof \WP_Error ) {
			return new \WP_Error(
				'composer_packages_save_failed',
				$post_id->get_error_message(),
				[ 'status' => 500 ]
			);
		}
		
		$response = $this->prepare_item_for_response(
			[
				'authentication_required' => $authentication_required,
				'created' => $is_new,
				'file' => Package::get_file_path( $name, $version ),
				'id' => $post_id,
				'name' => $name,
				'version' => $version,
			],
			$request
		);
		$response->set_status( $is_new ? 201 : 200 );
		
		return $response;
	}
	
	/**
	 * Check whether the current user is allowed to create a package.
	 * 
	 * @phpstan-param	\WP_REST_Request<array<string, mixed>>	$request
	 * 
	 * @param	\WP_REST_Request	$request Request instance
	 * @return	bool|\WP_Error True if allowed, WP_Error otherwise
	 */
	public function create_item_permissions_check( $request ): bool|\WP_Error { // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
		if ( \current_user_can( Post_Type::CAPABILITY ) ) {
			return true;
		}
		
		if ( ! \is_user_logged_in() ) {
			return new \WP_Error(
				'composer_packages_not_authenticated',
				\__( 'You need to authenticate to manage packages.', 'composer-packages' ),
				[ 'status' => 401 ]
			);
		}
		
		return new \WP_Error(
			'composer_packages_forbidden',
			\__( 'You are not allowed to manage packages.', 'composer-packages' ),
			[ 'status' => 403 ]
		);
	}
	
	/**
	 * Get the schema of a package, conforming to JSON Schema.
	 * 
	 * @return	mixed[] Item schema data
	 */
	public function get_item_schema(): array {
		if ( $this->schema !== null ) {
			return $this->add_additional_fields_schema( $this->schema );
		}
		
		$this->schema = [
			'$schema' => 'http://json-schema.org/draft-04/schema#',
			'properties' => [
				'authentication_required' => [
					'default' => true,
					'description' => \__( 'Whether downloading the package requires authentication.', 'composer-packages' ),
					'type' => 'boolean',
				],
				'created' => [
					'description' => \__( 'Whether the package has been created instead of updated.', 'composer-packages' ),
					'readonly' => true,
					'type' => 'boolean',
				],
				'file' => [
					'description' => \__( 'Absolute path of the package file.', 'composer-packages' ),
					'readonly' => true,
					'type' => 'string',
				],
				'id' => [
					'description' => \__( 'Unique identifier of the package.', 'composer-packages' ),
					'readonly' => true,
					'type' => 'integer',
				],
				'name' => [
					'arg_options' => [
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_name' ],
					],
					'description' => \__( 'Name of the product this package belongs to.', 'composer-packages' ),
					'required' => true,
					'type' => 'string',
				],
				'version' => [
					'arg_options' => [
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ $this, 'validate_version' ],
					],
					'description' => \__( 'Version of the package.', 'composer-packages' ),
					'required' => true,
					'type' => 'string',
				],
			],
			'title' => 'composer_package',
			'type' => 'object',
		];
		
		return $this->add_additional_fields_schema( $this->schema );
	}
	
	/**
	 * Prepare a package for the REST API response.
	 * 
	 * @phpstan-param	array<string, mixed>	$item
	 * @phpstan-param	\WP_REST_Request<array<string, mixed>>	$request
	 * 
	 * @param	mixed[]				$item Package data
	 * @param	\WP_REST_Request	$request Request instance
	 * @return	\WP_REST_Response Response instance
	 */
	public function prepare_item_for_response( $item, $request ): \WP_REST_Response { // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
		$fields = $this->get_fields_for_response( $request );
		$data = [];
		
		foreach ( $item as $field => $value ) {
			if ( \in_array( $field, $fields, true ) ) {
				$data[ $field ] = $value;
			}
		}
		
		return new \WP_REST_Response( $this->add_additional_fields_to_object( $data, $request ) );
	}
	
	/**
	 * Register the routes of this controller.
	 */
	public static function register_rest_routes(): void {
		( new self() )->register_routes();
	}
	
	/**
	 * Register the routes of this controller.
	 */
	public function register_routes(): void {
		\register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[ // phpcs:ignore SlevomatCodingStandard.Arrays.DisallowPartiallyKeyed.DisallowedPartiallyKeyed
				// phpcs:disable Universal.Arrays.MixedArrayKeyTypes.StringKey, Universal.Arrays.MixedKeyedUnkeyedArray.Found
				[
					'args' => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE ),
					'callback' => [ $this, 'create_item' ],
					'methods' => \WP_REST_Server::CREATABLE,
					'permission_callback' => [ $this, 'create_item_permissions_check' ],
				],
				'schema' => [ $this, 'get_public_item_schema' ],
				// phpcs:enable Universal.Arrays.MixedArrayKeyTypes.StringKey, Universal.Arrays.MixedKeyedUnkeyedArray.Found
			]
		);
	}
	
	/**
	 * Validate that a package name belongs to an existing product.
	 * 
	 * @phpstan-param	\WP_REST_Request<array<string, mixed>>	$request
	 * 
	 * @param	mixed				$value Value to validate
	 * @param	\WP_REST_Request	$request Request instance
	 * @param	string				$param Parameter name
	 * @return	bool|\WP_Error True if valid, WP_Error otherwise
	 */
	public function validate_name( mixed $value, \WP_REST_Request $request, string $param ): bool|\WP_Error {
		$is_valid = \rest_validate_request_arg( $value, $request, $param );
		
		if ( $is_valid instanceof \WP_Error ) {
			return $is_valid;
		}
		
		if ( ! \is_string( $value ) || empty( Product::get_by_name( $value ) ) ) {
			return new \WP_Error(
				'composer_packages_unknown_product',
				\__( 'There is no product with this name. Please add the product in the plugin settings first.', 'composer-packages' ),
				[ 'status' => 400 ]
			);
		}
		
		return true;
	}
	
	/**
	 * Validate a package version.
	 * 
	 * The version becomes part of the package filename, so it must not contain
	 * any characters that could be used to escape the products base path.
	 * 
	 * @phpstan-param	\WP_REST_Request<array<string, mixed>>	$request
	 * 
	 * @param	mixed				$value Value to validate
	 * @param	\WP_REST_Request	$request Request instance
	 * @param	string				$param Parameter name
	 * @return	bool|\WP_Error True if valid, WP_Error otherwise
	 */
	public function validate_version( mixed $value, \WP_REST_Request $request, string $param ): bool|\WP_Error {
		$is_valid = \rest_validate_request_arg( $value, $request, $param );
		
		if ( $is_valid instanceof \WP_Error ) {
			return $is_valid;
		}
		
		if (
			! \is_string( $value )
			|| \preg_match( '/^[A-Za-z0-9][A-Za-z0-9.+_-]*$/', $value ) !== 1
			|| \str_contains( $value, '..' )
		) {
			return new \WP_Error(
				'composer_packages_invalid_version',
				\__( 'The version may only contain letters, digits, dots, plus signs, underscores and hyphens, and must start with a letter or a digit.', 'composer-packages' ),
				[ 'status' => 400 ]
			);
		}
		
		return true;
	}
}
