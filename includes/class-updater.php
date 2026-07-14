<?php
/**
 * GitHub-powered plugin updates.
 *
 * Polls the repository's latest release; when the tag is newer than the
 * installed version, WordPress shows the normal "Update available" flow
 * and pulls the package straight from GitHub. No store, no license keys.
 *
 * Developed by Waweru | https://theewaweru.dev
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mpesa_Daraja_Updater {

	const GITHUB_REPO = 'theewaweru/mpesa-daraja-gateway';
	const ASSET_NAME  = 'mpesa-daraja-gateway.zip';
	const CACHE_KEY   = 'mpesa_daraja_release_info';
	const CACHE_TTL   = 6 * HOUR_IN_SECONDS;

	/** @var string Full path to the main plugin file. */
	private $file;

	/** @var string e.g. "mpesa-daraja-gateway/mpesa-daraja-gateway.php". */
	private $basename;

	/** @var string Installed version. */
	private $version;

	public function __construct( $file, $version ) {
		$this->file     = $file;
		$this->basename = plugin_basename( $file );
		$this->version  = $version;

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_details' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'keep_folder_name' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'purge_cache' ), 10, 2 );
	}

	/* ---------------------------------------------------------------
	 * GitHub API
	 * ------------------------------------------------------------- */

	/**
	 * Fetch (and cache) the latest release. Returns array or null.
	 */
	private function get_release() {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return empty( $cached['version'] ) ? null : $cached;
		}

		$resp = wp_remote_get(
			'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest',
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'mpesa-daraja-gateway; ' . home_url(),
				),
			)
		);

		if ( is_wp_error( $resp ) || 200 !== wp_remote_retrieve_response_code( $resp ) ) {
			// Back off for an hour on failure (rate limits, network, no releases yet).
			set_transient( self::CACHE_KEY, array( 'version' => '' ), HOUR_IN_SECONDS );
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( empty( $body['tag_name'] ) ) {
			set_transient( self::CACHE_KEY, array( 'version' => '' ), HOUR_IN_SECONDS );
			return null;
		}

		// Prefer the purpose-built zip asset; fall back to GitHub's source zipball.
		$package = $body['zipball_url'] ?? '';
		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			if ( self::ASSET_NAME === ( $asset['name'] ?? '' ) && ! empty( $asset['browser_download_url'] ) ) {
				$package = $asset['browser_download_url'];
				break;
			}
		}

		$release = array(
			'version'   => ltrim( (string) $body['tag_name'], 'vV' ),
			'package'   => $package,
			'url'       => $body['html_url'] ?? ( 'https://github.com/' . self::GITHUB_REPO ),
			'notes'     => (string) ( $body['body'] ?? '' ),
			'published' => (string) ( $body['published_at'] ?? '' ),
		);

		set_transient( self::CACHE_KEY, $release, self::CACHE_TTL );
		return $release;
	}

	/* ---------------------------------------------------------------
	 * WordPress update hooks
	 * ------------------------------------------------------------- */

	public function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$release = $this->get_release();

		$item = (object) array(
			'id'          => 'github.com/' . self::GITHUB_REPO,
			'slug'        => 'mpesa-daraja-gateway',
			'plugin'      => $this->basename,
			'new_version' => $this->version,
			'url'         => 'https://github.com/' . self::GITHUB_REPO,
			'package'     => '',
		);

		if ( $release && ! empty( $release['package'] ) && version_compare( $release['version'], $this->version, '>' ) ) {
			$item->new_version               = $release['version'];
			$item->package                   = $release['package'];
			$transient->response[ $this->basename ] = $item;
			unset( $transient->no_update[ $this->basename ] );
		} else {
			// Tell WordPress explicitly that we're current (enables auto-update UI).
			$transient->no_update[ $this->basename ] = $item;
			unset( $transient->response[ $this->basename ] );
		}

		return $transient;
	}

	/**
	 * Powers the "View details" popup on the Plugins screen.
	 */
	public function plugin_details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'mpesa-daraja-gateway' !== $args->slug ) {
			return $result;
		}

		$release = $this->get_release();
		if ( ! $release ) {
			return $result;
		}

		$notes = $release['notes']
			? '<pre style="white-space:pre-wrap;">' . esc_html( $release['notes'] ) . '</pre>'
			: 'See the full changelog on GitHub.';

		return (object) array(
			'name'          => 'M-Pesa Gateway for WooCommerce',
			'slug'          => 'mpesa-daraja-gateway',
			'version'       => $release['version'],
			'author'        => '<a href="https://theewaweru.dev">Waweru</a>',
			'homepage'      => 'https://github.com/' . self::GITHUB_REPO,
			'last_updated'  => $release['published'],
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => 'M-Pesa payments via Safaricom Daraja: STK Push, manual Paybill fallback with C2B auto-confirmation, hardened callbacks, and a payments analytics dashboard.',
				'changelog'   => $notes,
			),
		);
	}

	/**
	 * GitHub zipballs extract to e.g. "theewaweru-mpesa-daraja-gateway-abc1234".
	 * Rename the extracted folder to match the currently installed one so the
	 * update replaces the plugin instead of installing a duplicate.
	 */
	public function keep_folder_name( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->basename ) {
			return $source;
		}

		global $wp_filesystem;

		$desired = trailingslashit( $remote_source ) . dirname( $this->basename ) . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $desired ) ) {
			return $source;
		}

		if ( $wp_filesystem && $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $desired ) ) ) {
			return $desired;
		}

		return $source;
	}

	public function purge_cache( $upgrader, $hook_extra ) {
		if ( isset( $hook_extra['type'] ) && 'plugin' === $hook_extra['type'] ) {
			delete_transient( self::CACHE_KEY );
		}
	}
}
