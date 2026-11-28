<?php
/**
 * OptiVio — Machine API for WordPress plugins and PHP apps (/api/connector/v1/*).
 *
 * No session, no CSRF: every request is authenticated with HMAC-SHA256
 * (Connector_Signature) + timestamp + nonce, and rate limited per key and per IP.
 * Responses never contain secrets. No AI is ever called from here (RULES R5).
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 */

declare( strict_types = 1 );

namespace OptiVio\Controllers;

use OptiVio\Core\Database;
use OptiVio\Core\Logger;
use OptiVio\Core\Response;
use OptiVio\Repositories\Settings_Repository;
use OptiVio\Security\Connector_Signature;
use OptiVio\Security\Rate_Limiter;
use OptiVio\Services\App_Event_Ingestor;
use OptiVio\Services\Content_Ingestor;
use OptiVio\Services\Event_Ingestor;
use OptiVio\Services\Remote_Operations;

defined( 'OPTIVIO_ROOT' ) || exit;

/**
 * Connector API controller.
 */
final class Connector_Api_Controller extends Controller {

	/**
	 * Requests per minute per key for standard endpoints.
	 */
	private const KEY_RPM = 240;

	/**
	 * Requests per minute per key for historical backfill.
	 */
	private const BACKFILL_RPM = 30;

	/**
	 * POST /api/connector/v1/heartbeat — plugin / PHP app status and capabilities.
	 *
	 * @return void
	 */
	public function heartbeat(): void {
		[ $site, $data ] = $this->authenticate();

		$site_url   = (string) Database::instance()->get_var( 'SELECT url FROM sites WHERE id = ?', array( (int) $site['id'] ) );
		$remote_url = mb_substr( trim( (string) ( $data['remote_url'] ?? '' ) ), 0, 500 );
		$remote_ok  = '' !== $remote_url && false !== filter_var( $remote_url, FILTER_VALIDATE_URL ) && Remote_Operations::url_allowed( $remote_url, $site_url );
		$is_php_app = 'php_app' === (string) ( $site['cms'] ?? '' );

		$update = array(
			'connector_remote_url'   => $remote_ok ? $remote_url : null,
			'connector_status'       => 'connected',
			'connector_last_seen_at' => Database::now(),
			'plugin_version'         => mb_substr( sanitize_text_field( (string) ( $data['plugin_version'] ?? '' ) ), 0, 20 ) ?: null,
			'wp_version'             => mb_substr( sanitize_text_field( (string) ( $data['wp_version'] ?? '' ) ), 0, 20 ) ?: null,
			'has_yoast'              => ! empty( $data['has_yoast'] ) ? 1 : 0,
			'has_gravity_forms'      => ! empty( $data['has_gravity_forms'] ) ? 1 : 0,
		);

		$app_name    = mb_substr( sanitize_text_field( (string) ( $data['app'] ?? '' ) ), 0, 40 );
		$app_version = mb_substr( sanitize_text_field( (string) ( $data['app_version'] ?? '' ) ), 0, 20 );
		$php_version = mb_substr( sanitize_text_field( (string) ( $data['php_version'] ?? '' ) ), 0, 20 );
		$db_version  = isset( $data['db_version'] ) && is_numeric( $data['db_version'] ) ? absint( $data['db_version'] ) : null;

		if ( '' !== $app_name ) {
			$update['app_name'] = $app_name;
		}
		if ( '' !== $app_version ) {
			$update['app_version'] = $app_version;
		}
		if ( '' !== $php_version ) {
			$update['php_version'] = $php_version;
		}
		if ( null !== $db_version && $db_version > 0 ) {
			$update['db_version'] = $db_version;
		}

		$sync_state = self::sanitize_sync_state( $data );
		if ( null !== $sync_state ) {
			$update['sync_state'] = json_encode( $sync_state, JSON_UNESCAPED_UNICODE );
		}

		Database::instance()->update( 'sites', $update, array( 'id' => (int) $site['id'] ) );

		$accepts = $is_php_app
			? array( 'lead_upsert', 'job_upsert', 'contract_upsert' )
			: array( 'phone_click', 'form_entry' );

		Response::json(
			array(
				'ok'          => true,
				'server_time' => time(),
				'config'      => array(
					'spam'                   => array(
						'min_fill_seconds' => (int) Settings_Repository::get( 'spam.min_fill_seconds', 3 ),
						'blocked_words'    => array_values( (array) Settings_Repository::get( 'spam.blocked_words', array() ) ),
					),
					'max_events_per_request' => Event_Ingestor::MAX_EVENTS,
					'accepts'                => $accepts,
					'backfill_max_days'      => App_Event_Ingestor::BACKFILL_MAX_DAYS,
				),
			)
		);
	}

	/**
	 * POST /api/connector/v1/events — batch of events (WP or PHP app).
	 *
	 * @return void
	 */
	public function events(): void {
		[ $site, $data ] = $this->authenticate();

		$events = $data['events'] ?? null;
		if ( ! is_array( $events ) || empty( $events ) ) {
			Response::json( array( 'ok' => false, 'error' => 'no_events' ), 422 );
		}
		if ( count( $events ) > Event_Ingestor::MAX_EVENTS ) {
			Response::json( array( 'ok' => false, 'error' => 'too_many_events', 'max' => Event_Ingestor::MAX_EVENTS ), 413 );
		}

		$result = Event_Ingestor::ingest( $site, $events, false );
		Database::instance()->query(
			"UPDATE sites SET connector_last_seen_at = UTC_TIMESTAMP(), connector_status = 'connected' WHERE id = ?",
			array( (int) $site['id'] )
		);

		Response::json( array_merge( array( 'ok' => true ), $result ) );
	}

	/**
	 * POST /api/connector/v1/backfill — historical import for php_app sites (up to 730 days).
	 *
	 * @return void
	 */
	public function backfill(): void {
		[ $site, $data ] = $this->authenticate( self::BACKFILL_RPM, 'backfill' );

		if ( 'php_app' !== (string) ( $site['cms'] ?? '' ) ) {
			Response::json( array( 'ok' => false, 'error' => 'php_app_only' ), 403 );
		}

		$events = $data['events'] ?? null;
		if ( ! is_array( $events ) || empty( $events ) ) {
			Response::json( array( 'ok' => false, 'error' => 'no_events' ), 422 );
		}
		if ( count( $events ) > Event_Ingestor::MAX_EVENTS ) {
			Response::json( array( 'ok' => false, 'error' => 'too_many_events', 'max' => Event_Ingestor::MAX_EVENTS ), 413 );
		}

		$result = Event_Ingestor::ingest( $site, $events, true );
		Database::instance()->query(
			"UPDATE sites SET connector_last_seen_at = UTC_TIMESTAMP(), connector_status = 'connected' WHERE id = ?",
			array( (int) $site['id'] )
		);

		Response::json( array_merge( array( 'ok' => true ), $result ) );
	}

	/**
	 * POST /api/connector/v1/content — mirrored posts/terms with Yoast data.
	 *
	 * @return void
	 */
	public function content(): void {
		[ $site, $data ] = $this->authenticate();

		$items = $data['items'] ?? null;
		if ( ! is_array( $items ) || empty( $items ) ) {
			Response::json( array( 'ok' => false, 'error' => 'no_items' ), 422 );
		}
		if ( count( $items ) > Content_Ingestor::MAX_ITEMS ) {
			Response::json( array( 'ok' => false, 'error' => 'too_many_items', 'max' => Content_Ingestor::MAX_ITEMS ), 413 );
		}
		Response::json( array_merge( array( 'ok' => true ), Content_Ingestor::ingest( $site, $items ) ) );
	}

	/**
	 * Verifies signature, rate limits and decodes the JSON body.
	 *
	 * @param int    $rpm    Allowed requests per minute per key.
	 * @param string $bucket Bucket namespace.
	 * @return array{0:array,1:array} Site row and decoded body.
	 */
	private function authenticate( int $rpm = self::KEY_RPM, string $bucket = 'key' ): array {
		$ip_bucket = 'connector:ip:' . $this->request->ip();
		$blocked   = Rate_Limiter::blocked_for( $ip_bucket );
		if ( $blocked > 0 ) {
			header( 'Retry-After: ' . $blocked );
			Response::json( array( 'ok' => false, 'error' => 'rate_limited' ), 429 );
		}

		$body = $this->request->raw_body( 4194304 );
		if ( null === $body ) {
			Response::json( array( 'ok' => false, 'error' => 'payload_too_large' ), 413 );
		}

		$key    = $this->request->header( 'X-OptiVio-Key' );
		$result = Connector_Signature::verify(
			$key,
			$this->request->header( 'X-OptiVio-Timestamp' ),
			strtolower( $this->request->header( 'X-OptiVio-Nonce' ) ),
			strtolower( $this->request->header( 'X-OptiVio-Signature' ) ),
			'POST',
			$this->request->path(),
			$body
		);

		if ( ! $result['ok'] ) {
			// Failed authentications count against the IP (blocks key/secret guessing).
			Rate_Limiter::hit( $ip_bucket, 30, 600, 1800 );
			Logger::info( 'Connector auth failed', array( 'error' => $result['error'], 'path' => $this->request->path() ) );
			Response::json( array( 'ok' => false, 'error' => 'unauthorized' ), 401 );
		}

		$site       = (array) $result['site'];
		$key_bucket = 'connector:' . $bucket . ':' . $key;
		$key_wait   = Rate_Limiter::blocked_for( $key_bucket );
		if ( $key_wait > 0 || Rate_Limiter::hit( $key_bucket, $rpm, 60, 60 ) ) {
			header( 'Retry-After: ' . max( 1, $key_wait > 0 ? $key_wait : 60 ) );
			Response::json( array( 'ok' => false, 'error' => 'rate_limited' ), 429 );
		}
		if ( 'archived' === $site['status'] || 'paused' === $site['status'] ) {
			Response::json( array( 'ok' => false, 'error' => 'site_inactive' ), 409 );
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			Response::json( array( 'ok' => false, 'error' => 'invalid_json' ), 400 );
		}
		return array( $site, $data );
	}

	/**
	 * Extracts and sanitizes optional app sync metadata from a heartbeat body.
	 *
	 * @param array $data Heartbeat payload.
	 * @return array<string,mixed>|null
	 */
	private static function sanitize_sync_state( array $data ): ?array {
		$state = array();
		foreach ( array( 'tenant' => 64, 'timezone' => 64, 'currency' => 10 ) as $field => $max ) {
			if ( isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ) {
				$val = mb_substr( sanitize_text_field( (string) $data[ $field ] ), 0, $max );
				if ( '' !== $val ) {
					$state[ $field ] = $val;
				}
			}
		}
		if ( isset( $data['capabilities'] ) && is_array( $data['capabilities'] ) ) {
			$caps = array();
			foreach ( array_slice( $data['capabilities'], 0, 20 ) as $cap ) {
				if ( is_scalar( $cap ) ) {
					$clean = sanitize_key( (string) $cap );
					if ( '' !== $clean ) {
						$caps[] = $clean;
					}
				}
			}
			$state['capabilities'] = array_values( array_unique( $caps ) );
		}
		if ( isset( $data['outbox'] ) && is_array( $data['outbox'] ) ) {
			$ob              = $data['outbox'];
			$state['outbox'] = array(
				'pending'           => absint( $ob['pending'] ?? 0 ),
				'failed'            => absint( $ob['failed'] ?? 0 ),
				'oldest_pending_at' => isset( $ob['oldest_pending_at'] ) && is_string( $ob['oldest_pending_at'] ) ? mb_substr( sanitize_text_field( $ob['oldest_pending_at'] ), 0, 40 ) : null,
				'last_success_at'   => isset( $ob['last_success_at'] ) && is_string( $ob['last_success_at'] ) ? mb_substr( sanitize_text_field( $ob['last_success_at'] ), 0, 40 ) : null,
			);
		}
		return empty( $state ) ? null : $state;
	}
}
