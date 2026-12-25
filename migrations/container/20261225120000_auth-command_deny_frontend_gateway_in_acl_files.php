<?php

namespace EE\Migration;

use EE;
use EE\Migration\Base;
use EE\Model\Migration;
use function EE\Auth\Utils\get_frontend_gateways;
use function EE\Auth\Utils\get_wildcard_staging_dir;

class DenyFrontendGatewayInAclFiles extends Base {

	/**
	 * @var array ACL files changed by up(), mapped to their previous content.
	 */
	private $changed = [];

	/**
	 * Start of a directive: at a line start or after a `;`, outside a comment; \K puts the match offset there.
	 */
	const DIRECTIVE = '^(?:[^#\n]*?;[ \t]*)??\K[ \t]*';

	public function __construct() {

		parent::__construct();

		$this->skip_this_migration = $this->is_first_execution || empty( $this->get_acl_files() );
	}

	/**
	 * Adds a `deny` line for each frontend network gateway before the `allow` lines of every ACL file, as put_ips_to_file() now writes them.
	 *
	 * The files are edited in place, so entries and hand edits stay and no new file is written while an older nginx-proxy runs.
	 * Without a known gateway the files stay unchanged and the migration isn't recorded, so the next update tries again.
	 *
	 * @throws \Exception When a file can't be read or written; the files changed so far are restored first.
	 */
	public function up() {

		if ( $this->skip_this_migration ) {
			EE::debug( 'Skipping the ACL gateway migration: there are no ACL files.' );

			return;
		}

		try {
			$gateways = get_frontend_gateways();
		} catch ( \Exception $e ) {
			EE::warning( $e->getMessage() . ' The ACL files were left unchanged; this is retried on the next EasyEngine update.' );
			register_shutdown_function( [ self::class, 'forget' ] );

			return;
		}

		try {
			foreach ( $this->get_acl_files() as $file ) {
				$this->add_deny_lines( $file, $gateways );
			}
		} catch ( \Exception $e ) {
			$this->down();
			throw $e;
		}

		if ( $this->changed && false === $this->reload_proxy() ) {
			EE::warning( 'The ACL files now deny the frontend network gateway, but nginx-proxy keeps serving the previous ones until it reloads.' );
			EE::warning( 'Fix the nginx error above, then run `ee service reload nginx-proxy`.' );
		}
	}

	/**
	 * Restores the files changed by up().
	 *
	 * @throws \Exception
	 */
	public function down() {

		foreach ( $this->changed as $file => $content ) {
			$this->fs->dumpFile( $file, $content );
		}

		if ( $this->changed ) {
			$this->reload_proxy();
		}
		$this->changed = [];
	}

	/**
	 * Drops the migration row the runner records after up(), so a run that couldn't determine the gateway is retried.
	 */
	public static function forget() {

		foreach ( Migration::where( 'migration', basename( __FILE__ ) ) as $row ) {
			$row->delete();
		}
	}

	/**
	 * Inserts the gateway `deny` lines missing before the first `allow` directive, right in front of it.
	 *
	 * @param string $file     ACL file.
	 * @param array  $gateways Gateway addresses.
	 *
	 * @throws \Exception When the file can't be read or written.
	 */
	private function add_deny_lines( string $file, array $gateways ) {

		$content = file_get_contents( $file );
		if ( false === $content ) {
			throw new \Exception( "Could not read $file" );
		}

		if ( ! preg_match( '/' . self::DIRECTIVE . 'satisfy[ \t]+any[ \t]*;/m', $content ) ) {
			// With `satisfy all` the gateway already needs the login; anything else EE didn't write.
			$deny = 'deny ' . implode( ';` and `deny ', $gateways ) . ';';
			EE::warning( "Left $file unchanged: it has no `satisfy any;` line. If it whitelists addresses, add `$deny` before its `allow` lines." );

			return;
		}

		// Only a `deny` before the first `allow` takes effect; without an `allow` the gateway isn't let through anyway.
		if ( ! preg_match( '/' . self::DIRECTIVE . 'allow[ \t]/m', $content, $allow, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		$before_allow = substr( $content, 0, $allow[0][1] );
		$missing      = array_filter(
			$gateways,
			function ( $gateway ) use ( $before_allow ) {
				return ! preg_match( '/' . self::DIRECTIVE . 'deny[ \t]+' . preg_quote( $gateway, '/' ) . '[ \t]*;/m', $before_allow );
			}
		);
		if ( empty( $missing ) ) {
			return;
		}

		$deny = 'deny ' . implode( ";\ndeny ", $missing ) . ";\n";

		$this->fs->dumpFile( $file, $before_allow . $deny . substr( $content, $allow[0][1] ) );
		$this->changed[ $file ] = $content;
	}

	/**
	 * @return array Live ACL files, including `default_acl`, and the ones staged for a pending nginx-proxy update.
	 */
	private function get_acl_files() {

		$live   = glob( EE_ROOT_DIR . '/services/nginx-proxy/vhost.d/*_acl' ) ?: [];
		$staged = glob( get_wildcard_staging_dir() . '/vhost.d/*_acl' ) ?: [];

		return array_merge( $live, $staged );
	}

	/**
	 * @return bool|null Whether the reload succeeded, null when nginx-proxy isn't running (it reads the files when it starts).
	 */
	private function reload_proxy() {

		if ( 'running' !== \EE_DOCKER::container_status( EE_PROXY_TYPE ) ) {
			return null;
		}

		$reload = \EE\Site\Utils\reload_global_nginx_proxy();

		return false !== $reload && 0 === $reload->return_code;
	}
}
