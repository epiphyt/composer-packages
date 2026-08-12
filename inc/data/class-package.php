<?php
declare(strict_types = 1);

namespace epiphyt\Composer_Packages\data;

use epiphyt\Composer_Packages\Plugin;
use epiphyt\Composer_Packages\Post_Type;
use WP_Query;

/**
 * Package data functionality.
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Composer_Packages
 */
final class Package {
	/**
	 * Get a package.
	 * 
	 * @param	string	$name Package name
	 * @param	string	$version Package version
	 * @return	bool Whether the package has been found and downloaded
	 */
	public static function get( string $name, string $version ): bool {
		$data = self::get_data( $name, $version );
		
		if ( ! empty( $data['file'] ) && \file_exists( $data['file'] ) ) {
			\header( 'Content-Type: application/zip' );
			\header( 'Content-Transfer-Encoding: Binary' );
			\header( 'Content-Disposition: attachment; filename="' . \basename( $data['file'] ) . '"' );
			\readfile( $data['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			
			return true;
		}
		
		return false;
	}
	
	/**
	 * Get package data
	 * 
	 * @param	string	$name Package name
	 * @param	string	$version Package version
	 * @return	array{}|array{authentication_required: bool, file: string, name: string, version: string} Package data
	 */
	public static function get_data( string $name, string $version ): array {
		$post_id = self::get_post_id( $name, $version );
		
		if ( $post_id === 0 ) {
			return [];
		}
		
		$name = Plugin::mixed_to_string( \get_post_meta( $post_id, 'name', true ) );
		$authentication_required = Plugin::mixed_to_string( \get_post_meta( $post_id, 'authentication_required', true ) ) === 'yes';
		$version = Plugin::mixed_to_string( \get_post_meta( $post_id, 'version', true ) );
		
		return [
			'authentication_required' => $authentication_required,
			'file' => self::get_file_path( $name, $version ),
			'name' => $name,
			'version' => $version,
		];
	}
	
	/**
	 * Get list of package data.
	 * 
	 * @return	array{}|array{array{name: string, url: array{package: string, version: string}, version: string}} List of package data
	 */
	public static function get_data_list(): array {
		$query = new WP_Query( [
			'fields' => 'ids',
			'no_found_posts' => true,
			'posts_per_page' => -1,
			'post_type' => Post_Type::PACKAGE_NAME,
		] );
		$packages = [];
		$post_ids = $query->get_posts();
		
		if ( empty( $post_ids ) ) {
			return [];
		}
		
		/** @var int $post_id */
		foreach ( $post_ids as $post_id ) {
			$packages[] = [
				'name' => Plugin::mixed_to_string( \get_post_meta( $post_id, 'name', true ) ),
				'url' => \home_url( '?' . \http_build_query( [
					'name' => Plugin::mixed_to_string( \get_post_meta( $post_id, 'name', true ) ),
					'version' => Plugin::mixed_to_string( \get_post_meta( $post_id, 'version', true ) ),
				] ) ),
				'version' => Plugin::mixed_to_string( \get_post_meta( $post_id, 'version', true ) ),
			];
		}
		
		return $packages;
	}
	
	/**
	 * Get the absolute path of a package file.
	 * 
	 * @since	1.2.0
	 * 
	 * @param	string	$name Package name
	 * @param	string	$version Package version
	 * @return	string Absolute package file path
	 */
	public static function get_file_path( string $name, string $version ): string {
		if ( empty( $name ) ) {
			return '';
		}
		
		// name and version become part of the filename, so they must not be able
		// to escape the base path
		foreach ( [ $name, $version ] as $filename_part ) {
			if (
				\str_contains( $filename_part, '/' )
				|| \str_contains( $filename_part, '\\' )
				|| \str_contains( $filename_part, '..' )
			) {
				return '';
			}
		}
		
		$product = Product::get_by_name( $name );
		$path = \rtrim( $product['base_path'] ?? '', '/' );
		
		if ( empty( $path ) || $path === '/' || \str_contains( $path, '..' ) ) {
			return '';
		}
		
		return \sprintf( '%1$s/%2$s-v%3$s.zip', $path, $name, $version );
	}
	
	/**
	 * Get the post ID of a package by name and version.
	 * 
	 * @since	1.2.0
	 * 
	 * @param	string	$name Package name
	 * @param	string	$version Package version
	 * @return	int Post ID, or 0 if the package doesn’t exist
	 */
	public static function get_post_id( string $name, string $version ): int {
		$query = new WP_Query( [
			'fields' => 'ids',
			'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query, SlevomatCodingStandard.Arrays.DisallowPartiallyKeyed.DisallowedPartiallyKeyed
				'relation' => 'AND',
				// phpcs:disable Universal.Arrays.MixedArrayKeyTypes.ImplicitNumericKey, Universal.Arrays.MixedKeyedUnkeyedArray.Found
				[
					'key' => 'name',
					'value' => $name,
				],
				[
					'key' => 'version',
					'value' => $version,
				],
				// phpcs:enable Universal.Arrays.MixedArrayKeyTypes.ImplicitNumericKey, Universal.Arrays.MixedKeyedUnkeyedArray.Found
			],
			'no_found_posts' => true,
			'posts_per_page' => 1,
			'post_type' => Post_Type::PACKAGE_NAME,
		] );
		$post_ids = $query->get_posts();
		
		if ( empty( $post_ids ) ) {
			return 0;
		}
		
		/** @var int $post_id */
		$post_id = \reset( $post_ids );
		
		return $post_id;
	}
	
	/**
	 * Get a human readable message for a PHP file upload error code.
	 * 
	 * @since	1.2.0
	 * 
	 * @param	int		$error PHP file upload error code
	 * @return	string Error message
	 */
	private static function get_upload_error_message( int $error ): string {
		switch ( $error ) {
			case \UPLOAD_ERR_INI_SIZE:
			case \UPLOAD_ERR_FORM_SIZE:
				return \sprintf(
					/* translators: maximum upload file size */
					\__( 'The uploaded file exceeds the maximum upload file size of %s.', 'composer-packages' ),
					\size_format( \wp_max_upload_size() ) ?: '0 B'
				);
			case \UPLOAD_ERR_PARTIAL:
				return \__( 'The file has been uploaded only partially.', 'composer-packages' );
			case \UPLOAD_ERR_NO_FILE:
				return \__( 'No file has been uploaded.', 'composer-packages' );
			case \UPLOAD_ERR_NO_TMP_DIR:
			case \UPLOAD_ERR_CANT_WRITE:
				return \__( 'The uploaded file could not be written to a temporary directory on the server.', 'composer-packages' );
			case \UPLOAD_ERR_EXTENSION:
				return \__( 'A PHP extension stopped the file upload.', 'composer-packages' );
			default:
				return \__( 'The file could not be uploaded.', 'composer-packages' );
		}
	}
	
	/**
	 * Create or update a package.
	 * 
	 * @since	1.2.0
	 * 
	 * @param	string	$name Package name
	 * @param	string	$version Package version
	 * @param	bool	$authentication_required Whether downloading the package requires authentication
	 * @return	int|\WP_Error Post ID on success, WP_Error on failure
	 */
	public static function save( string $name, string $version, bool $authentication_required ): int|\WP_Error {
		$post_id = self::get_post_id( $name, $version );
		$title = Post_Type::get_generated_title( $name, $version );
		$post_data = [
			'post_status' => 'publish',
			'post_type' => Post_Type::PACKAGE_NAME,
		];
		
		// don’t overwrite an existing title with an empty one
		if ( ! empty( $title ) ) {
			$post_data['post_title'] = $title;
		}
		
		if ( $post_id !== 0 ) {
			$post_data['ID'] = $post_id;
			$saved_post_id = \wp_update_post( $post_data, true );
		}
		else {
			$saved_post_id = \wp_insert_post( $post_data, true );
		}
		
		if ( $saved_post_id instanceof \WP_Error ) {
			return $saved_post_id;
		}
		
		\update_post_meta( $saved_post_id, 'name', $name );
		\update_post_meta( $saved_post_id, 'version', $version );
		
		if ( $authentication_required ) {
			\update_post_meta( $saved_post_id, 'authentication_required', 'yes' );
		}
		else {
			\delete_post_meta( $saved_post_id, 'authentication_required' );
		}
		
		return $saved_post_id;
	}
	
	/**
	 * Store an uploaded package file at its canonical location.
	 * 
	 * @since	1.2.0
	 * 
	 * @param	array{error?: int, name?: string, size?: int, tmp_name?: string, type?: string}	$file Uploaded file out of $_FILES
	 * @param	string	$name Package name
	 * @param	string	$version Package version
	 * @return	string|\WP_Error Absolute path of the stored file, WP_Error on failure
	 */
	public static function store_file( array $file, string $name, string $version ): string|\WP_Error {
		$error = $file['error'] ?? \UPLOAD_ERR_NO_FILE;
		
		if ( $error !== \UPLOAD_ERR_OK ) {
			return new \WP_Error( 'composer_packages_invalid_file', self::get_upload_error_message( $error ), [ 'status' => 400 ] );
		}
		
		$tmp_name = $file['tmp_name'] ?? '';
		
		if ( empty( $tmp_name ) || ! \is_uploaded_file( $tmp_name ) ) {
			return new \WP_Error(
				'composer_packages_invalid_file',
				\__( 'The uploaded file could not be found.', 'composer-packages' ),
				[ 'status' => 400 ]
			);
		}
		
		$filetype = \wp_check_filetype_and_ext( $tmp_name, $file['name'] ?? '', [ 'zip' => 'application/zip' ] );
		
		if ( $filetype['ext'] !== 'zip' ) {
			return new \WP_Error(
				'composer_packages_invalid_file',
				\__( 'The uploaded file is not a ZIP file.', 'composer-packages' ),
				[ 'status' => 400 ]
			);
		}
		
		$target = self::get_file_path( $name, $version );
		
		if ( empty( $target ) ) {
			return new \WP_Error(
				'composer_packages_invalid_base_path',
				\__( 'The base path of this product is unset or invalid. Please configure it in the plugin settings.', 'composer-packages' ),
				[ 'status' => 400 ]
			);
		}
		
		$directory = \dirname( $target );
		
		if ( ! \is_dir( $directory ) || ! \wp_is_writable( $directory ) ) {
			return new \WP_Error(
				'composer_packages_upload_failed',
				\__( 'The base path of this product doesn’t exist or is not writable.', 'composer-packages' ),
				[ 'status' => 500 ]
			);
		}
		
		if ( ! \move_uploaded_file( $tmp_name, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_move_uploaded_file
			return new \WP_Error(
				'composer_packages_upload_failed',
				\__( 'The uploaded file could not be stored.', 'composer-packages' ),
				[ 'status' => 500 ]
			);
		}
		
		return $target;
	}
}
