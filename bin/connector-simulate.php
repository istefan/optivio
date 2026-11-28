<?php
/**
 * OptiVio — Connector simulator (development / QA only).
 *
 * Sends correctly signed requests to the connector API exactly like the WordPress plugin
 * or TerenPRO (with --scenario=terenpro).
 *
 * Usage:
 *   php bin/connector-simulate.php --site=ID [--scenario=wp|terenpro] [--clicks=5] [--forms=3] [--spam=1] [--replay] [--base=http://optivio.test]
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 */

declare( strict_types = 1 );

require __DIR__ . '/cli-bootstrap.php';

use OptiVio\Core\Config;
use OptiVio\Core\Database;
use OptiVio\Repositories\Sites_Repository;
use OptiVio\Security\Connector_Signature;
use OptiVio\Services\App_Lead_Matcher;

if ( ! Config::is_dev() ) {
	fwrite( STDERR, "Simulatorul rulează doar cu app_env = development.\n" ); // phpcs:ignore
	exit( 1 );
}

$ov_opts     = ov_cli_options( $argv );
$ov_sid      = absint( $ov_opts['site'] ?? 0 );
$ov_scenario = sanitize_key( (string) ( $ov_opts['scenario'] ?? 'wp' ) );
$ov_key      = (string) Database::instance()->get_var( 'SELECT connector_key_id FROM sites WHERE id = ?', array( $ov_sid ) );
$ov_site     = '' !== $ov_key ? Sites_Repository::find_by_connector_key( $ov_key ) : null;
if ( null === $ov_site ) {
	fwrite( STDERR, "Site inexistent sau fără cheie de conector activă.\n" ); // phpcs:ignore
	exit( 1 );
}
$ov_base   = rtrim( (string) ( $ov_opts['base'] ?? Config::get( 'app_url' ) ), '/' );
$ov_domain = (string) Database::instance()->get_var( 'SELECT url FROM sites WHERE id = ?', array( $ov_sid ) );

$ov_send = static function ( string $path, array $payload, array $extra = array() ) use ( $ov_base, $ov_key, $ov_site ): array {
	$body    = (string) json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$headers = array_merge( Connector_Signature::headers( $ov_key, (string) $ov_site['secret'], 'POST', $path, $body ), $extra );
	$lines   = array( 'Content-Type: application/json' );
	foreach ( $headers as $name => $value ) {
		$lines[] = $name . ': ' . $value;
	}
	$ch = curl_init( $ov_base . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
	curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
		$ch,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => $lines,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 20,
		)
	);
	$response = (string) curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
	$status   = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
	return array( $status, $response, $headers );
};

$ov_uuid = static function (): string {
	$b    = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
	$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
};

if ( 'terenpro' === $ov_scenario ) {
	[ $ov_code, $ov_body ] = $ov_send(
		'/api/connector/v1/heartbeat',
		array(
			'plugin_version' => '1.0.0-rc.1',
			'wp_version'     => 'php-' . PHP_VERSION,
			'app'            => 'terenpro',
			'app_version'    => '1.0.0-rc.1',
			'php_version'    => PHP_VERSION,
			'db_version'     => 20,
			'tenant'         => 'firma-demo',
			'timezone'       => 'Europe/Bucharest',
			'currency'       => 'RON',
			'capabilities'   => array( 'lead_upsert', 'job_upsert', 'contract_upsert', 'backfill' ),
			'outbox'         => array(
				'pending'         => 0,
				'failed'          => 0,
				'last_success_at' => gmdate( 'c' ),
			),
		)
	);
	fwrite( STDOUT, "terenpro heartbeat: {$ov_code} {$ov_body}\n" ); // phpcs:ignore

	$ov_now   = time();
	$ov_ver   = $ov_now;
	$ov_phone = App_Lead_Matcher::contact_hmac( (string) $ov_site['secret'], '722123456' );
	$ov_events = array(
		// 1. Phone lead refused on capacity.
		array(
			'type'            => 'lead_upsert',
			'schema'          => 1,
			'uuid'            => $ov_uuid(),
			'key'             => 'terenpro:firma-demo:request:1001',
			'version'         => $ov_ver,
			'idempotency_key' => 'terenpro:firma-demo:request:1001:v' . $ov_ver,
			'occurred_at'     => gmdate( 'c', $ov_now - 180 ),
			'deleted'         => false,
			'lead'            => array(
				'id'                => 1001,
				'created_at'        => gmdate( 'c', $ov_now - 300 ),
				'received_at'       => gmdate( 'c', $ov_now - 300 ),
				'contact_channel'   => 'phone',
				'source'            => array( 'code' => 'Telefonic', 'label' => 'Telefonic' ),
				'status'            => 'refused',
				'outcome'           => 'rejected_capacity',
				'outcome_reason'    => array( 'code' => 'Fara disponibilitate', 'label' => 'Fără disponibilitate în intervalul dorit' ),
				'decided_at'        => gmdate( 'c', $ov_now - 180 ),
				'trade'             => array( 'code' => 'instalatii', 'label' => 'Instalații sanitare' ),
				'intervention_type' => array( 'code' => 'desfundare', 'label' => 'Desfundare' ),
				'priority'          => array( 'code' => 'urgent', 'label' => 'Urgent' ),
				'area'              => array( 'locality' => 'București', 'county' => 'București' ),
				'returning_client'  => false,
				'contact'           => array( 'phone_hmac' => $ov_phone, 'email_hmac' => null ),
				'attribution'       => array(),
			),
		),
		// 2. Form lead with gclid accepted.
		array(
			'type'            => 'lead_upsert',
			'schema'          => 1,
			'uuid'            => $ov_uuid(),
			'key'             => 'terenpro:firma-demo:request:1002',
			'version'         => $ov_ver + 1,
			'idempotency_key' => 'terenpro:firma-demo:request:1002:v' . ( $ov_ver + 1 ),
			'occurred_at'     => gmdate( 'c', $ov_now - 120 ),
			'deleted'         => false,
			'lead'            => array(
				'id'                => 1002,
				'created_at'        => gmdate( 'c', $ov_now - 600 ),
				'received_at'       => gmdate( 'c', $ov_now - 600 ),
				'contact_channel'   => 'form',
				'source'            => array( 'code' => 'Formular site', 'label' => 'Formular site' ),
				'status'            => 'scheduled',
				'outcome'           => 'accepted',
				'outcome_reason'    => array( 'code' => 'DA', 'label' => 'DA (programată)' ),
				'decided_at'        => gmdate( 'c', $ov_now - 540 ),
				'trade'             => array( 'code' => 'instalatii', 'label' => 'Instalații sanitare' ),
				'intervention_type' => array( 'code' => 'desfundare', 'label' => 'Desfundare' ),
				'area'              => array( 'locality' => 'Voluntari', 'county' => 'Ilfov' ),
				'client_key'        => 'terenpro:firma-demo:client:501',
				'returning_client'  => false,
				'contact'           => array( 'phone_hmac' => $ov_phone, 'email_hmac' => null ),
				'attribution'       => array(
					'gclid'        => 'Cj0KCQ' . bin2hex( random_bytes( 6 ) ),
					'utm_source'   => 'google',
					'utm_medium'   => 'cpc',
					'utm_campaign' => 'Urgente-Search',
					'utm_term'     => 'instalator non stop',
					'landing_page' => $ov_domain . '/urgente/',
				),
			),
		),
		// 3. Job collected.
		array(
			'type'            => 'job_upsert',
			'schema'          => 1,
			'uuid'            => $ov_uuid(),
			'key'             => 'terenpro:firma-demo:job:5001',
			'version'         => $ov_ver + 2,
			'idempotency_key' => 'terenpro:firma-demo:job:5001:v' . ( $ov_ver + 2 ),
			'occurred_at'     => gmdate( 'c', $ov_now - 60 ),
			'deleted'         => false,
			'job'             => array(
				'id'              => 5001,
				'request_key'     => 'terenpro:firma-demo:request:1002',
				'client_key'      => 'terenpro:firma-demo:client:501',
				'company_key'     => 'terenpro:firma-demo:company:1',
				'created_at'      => gmdate( 'c', $ov_now - 540 ),
				'status'          => 'collected',
				'source'          => array( 'code' => 'Formular site', 'label' => 'Formular site' ),
				'contact_channel' => 'form',
				'trade'           => array( 'code' => 'instalatii', 'label' => 'Instalații sanitare' ),
				'area'            => array( 'locality' => 'Voluntari', 'county' => 'Ilfov' ),
				'flags'           => array( 'subscriber' => false, 'warranty' => false, 'worker_type' => 'collaborator' ),
				'timeline'        => array(
					'finished_at'  => gmdate( 'c', $ov_now - 120 ),
					'invoiced_at'  => gmdate( 'c', $ov_now - 90 ),
					'collected_at' => gmdate( 'c', $ov_now - 60 ),
				),
				'duration_min'    => array( 'planned' => 60, 'actual' => 75 ),
				'money'           => array(
					'currency'     => 'RON',
					'vat_included' => true,
					'estimate'     => array( 'labour' => 350, 'materials' => 0, 'total' => 350 ),
					'revenue'      => array( 'labour' => 400, 'materials' => 85, 'extra' => 0, 'total' => 485 ),
					'costs'        => array( 'worker' => 200, 'materials' => 60, 'total' => 260 ),
					'margin'       => 225,
					'final'        => true,
				),
				'invoice'         => array( 'issued' => true, 'storno' => false, 'external' => false ),
			),
		),
		// 4. Job amount correction (higher version => updated).
		array(
			'type'            => 'job_upsert',
			'schema'          => 1,
			'uuid'            => $ov_uuid(),
			'key'             => 'terenpro:firma-demo:job:5001',
			'version'         => $ov_ver + 3,
			'idempotency_key' => 'terenpro:firma-demo:job:5001:v' . ( $ov_ver + 3 ),
			'occurred_at'     => gmdate( 'c', $ov_now - 30 ),
			'deleted'         => false,
			'job'             => array(
				'id'              => 5001,
				'request_key'     => 'terenpro:firma-demo:request:1002',
				'client_key'      => 'terenpro:firma-demo:client:501',
				'created_at'      => gmdate( 'c', $ov_now - 540 ),
				'status'          => 'collected',
				'contact_channel' => 'form',
				'area'            => array( 'locality' => 'Voluntari', 'county' => 'Ilfov' ),
				'timeline'        => array( 'finished_at' => gmdate( 'c', $ov_now - 120 ), 'collected_at' => gmdate( 'c', $ov_now - 60 ) ),
				'money'           => array(
					'currency'     => 'RON',
					'vat_included' => true,
					'revenue'      => array( 'labour' => 450, 'materials' => 85, 'extra' => 0, 'total' => 535 ),
					'costs'        => array( 'worker' => 220, 'materials' => 60, 'total' => 280 ),
					'margin'       => 255,
					'final'        => true,
				),
			),
		),
		// 5. Maintenance contract.
		array(
			'type'            => 'contract_upsert',
			'schema'          => 1,
			'uuid'            => $ov_uuid(),
			'key'             => 'terenpro:firma-demo:contract:301',
			'version'         => $ov_ver + 4,
			'idempotency_key' => 'terenpro:firma-demo:contract:301:v' . ( $ov_ver + 4 ),
			'occurred_at'     => gmdate( 'c', $ov_now - 20 ),
			'deleted'         => false,
			'contract'        => array(
				'id'                => 301,
				'client_key'        => 'terenpro:firma-demo:client:501',
				'status'            => 'active',
				'start_date'        => gmdate( 'Y-m-d' ),
				'frequency'         => array( 'code' => 'lunar', 'label' => 'Lunar' ),
				'monthly_value'     => 650.00,
				'visit_cost'        => 180.00,
				'visits_done'       => 1,
				'visit_costs_total' => 180.00,
				'created_at'        => gmdate( 'c', $ov_now - 20 ),
			),
		),
	);

	[ $ov_code, $ov_body, $ov_headers ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ) );
	fwrite( STDOUT, "terenpro events: {$ov_code} {$ov_body}\n" ); // phpcs:ignore

	// Backfill test (120 days ago).
	$ov_old_ts = $ov_now - 120 * 86400;
	$ov_bf     = array(
		array(
			'type'            => 'lead_upsert',
			'schema'          => 1,
			'uuid'            => $ov_uuid(),
			'key'             => 'terenpro:firma-demo:request:901',
			'version'         => $ov_ver + 5,
			'idempotency_key' => 'terenpro:firma-demo:request:901:v' . ( $ov_ver + 5 ),
			'occurred_at'     => gmdate( 'c', $ov_old_ts ),
			'deleted'         => false,
			'lead'            => array(
				'id'              => 901,
				'created_at'      => gmdate( 'c', $ov_old_ts ),
				'received_at'     => gmdate( 'c', $ov_old_ts ),
				'contact_channel' => 'phone',
				'status'          => 'refused',
				'outcome'         => 'rejected_area',
				'outcome_reason'  => array( 'code' => 'Zona neacoperita', 'label' => 'Zonă neacoperită' ),
				'area'            => array( 'locality' => 'Ploiești', 'county' => 'Prahova' ),
			),
		),
	);
	[ $ov_code, $ov_body ] = $ov_send( '/api/connector/v1/backfill', array( 'events' => $ov_bf ) );
	fwrite( STDOUT, "terenpro backfill (120d): {$ov_code} {$ov_body}\n" ); // phpcs:ignore

	if ( isset( $ov_opts['replay'] ) ) {
		[ $ov_code, $ov_body ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ), $ov_headers );
		fwrite( STDOUT, "replay same signature: {$ov_code} {$ov_body}\n" ); // phpcs:ignore
		[ $ov_code, $ov_body ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ) );
		fwrite( STDOUT, "resend same events (new signature): {$ov_code} {$ov_body}\n" ); // phpcs:ignore
	}
	exit( 0 );
}

[ $ov_code, $ov_body ] = $ov_send(
	'/api/connector/v1/heartbeat',
	array(
		'plugin_version'    => '1.0.0',
		'wp_version'        => '6.8',
		'has_yoast'         => true,
		'has_gravity_forms' => true,
	)
);
fwrite( STDOUT, "heartbeat: {$ov_code} {$ov_body}\n" ); // phpcs:ignore

$ov_events = array();
$ov_terms  = array( 'instalator non stop', 'teava sparta', 'desfundare canalizare' );
for ( $i = 0; $i < absint( $ov_opts['clicks'] ?? 5 ); $i++ ) {
	$ov_ads      = 0 === $i % 2;
	$ov_events[] = array(
		'type'        => 'phone_click',
		'uuid'        => $ov_uuid(),
		'occurred_at' => gmdate( 'c', time() - mt_rand( 60, 7200 ) ),
		'phone'       => '0722 000 111',
		'page_url'    => $ov_domain . '/urgente/',
		'user_agent'  => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148',
		'ip'          => '86.12.34.' . mt_rand( 1, 250 ),
		'attribution' => $ov_ads
			? array(
				'gclid'        => 'Cj0KCQ' . bin2hex( random_bytes( 6 ) ),
				'utm_source'   => 'google',
				'utm_medium'   => 'cpc',
				'utm_campaign' => 'Urgente-Search',
				'utm_term'     => $ov_terms[ $i % 3 ],
				'landing_page' => $ov_domain . '/urgente/',
			)
			: array(
				'referrer'     => 'https://www.google.com/',
				'landing_page' => $ov_domain . '/',
			),
	);
}
for ( $i = 0; $i < absint( $ov_opts['forms'] ?? 3 ); $i++ ) {
	$ov_events[] = array(
		'type'        => 'form_entry',
		'entry_id'    => mt_rand( 100000, 999999 ),
		'form_id'     => 1,
		'form_title'  => 'Cerere ofertă',
		'occurred_at' => gmdate( 'c', time() - mt_rand( 60, 7200 ) ),
		'page_url'    => $ov_domain . '/contact/',
		'user_agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
		'ip'          => '86.12.35.' . mt_rand( 1, 250 ),
		'fields'      => array(
			'Nume'    => 'Maria Ionescu',
			'Telefon' => '0733 222 ' . mt_rand( 100, 999 ),
			'Email'   => 'maria' . mt_rand( 1, 99 ) . '@exemplu.ro',
			'Mesaj'   => 'Bună ziua, avem o scurgere la baie, puteți veni azi?',
		),
		'flags'       => array(
			'honeypot'     => false,
			'fill_seconds' => 42,
		),
		'attribution' => array(
			'utm_source'   => 'google',
			'utm_medium'   => 'organic',
			'landing_page' => $ov_domain . '/',
		),
	);
}
for ( $i = 0; $i < absint( $ov_opts['spam'] ?? 1 ); $i++ ) {
	$ov_events[] = array(
		'type'        => 'form_entry',
		'entry_id'    => mt_rand( 100000, 999999 ),
		'form_id'     => 1,
		'form_title'  => 'Cerere ofertă',
		'occurred_at' => gmdate( 'c', time() - 30 ),
		'page_url'    => $ov_domain . '/contact/',
		'ip'          => '45.88.1.1',
		'fields'      => array(
			'Nume'  => 'SEO Expert',
			'Email' => 'seo@mailinator.com',
			'Mesaj' => 'WE OFFER SEO SERVICES AND BACKLINKS https://spam.example https://spam2.example http://x.example',
		),
		'flags'       => array(
			'honeypot'     => true,
			'fill_seconds' => 0.8,
		),
		'attribution' => array(),
	);
}

[ $ov_code, $ov_body, $ov_headers ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ) );
$ov_res = json_decode( $ov_body, true );
fwrite( STDOUT, sprintf( "events: %d stored=%s duplicates=%s invalid=%s\n", $ov_code, $ov_res['stored'] ?? '?', $ov_res['duplicates'] ?? '?', $ov_res['invalid'] ?? '?' ) ); // phpcs:ignore
foreach ( (array) ( $ov_res['results'] ?? array() ) as $ov_r ) {
	if ( isset( $ov_r['spam_status'] ) ) {
		fwrite( STDOUT, '  form #' . $ov_r['index'] . ' => ' . $ov_r['spam_status'] . "\n" ); // phpcs:ignore
	}
}

if ( isset( $ov_opts['replay'] ) ) {
	[ $ov_code, $ov_body ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ), $ov_headers );
	fwrite( STDOUT, "replay same signature: {$ov_code} {$ov_body}\n" ); // phpcs:ignore
	[ $ov_code, $ov_body ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ) );
	fwrite( STDOUT, 'resend same events (new signature): ' . $ov_code . ' ' . substr( $ov_body, 0, 60 ) . "\n" ); // phpcs:ignore
	[ $ov_code, $ov_body ] = $ov_send( '/api/connector/v1/events', array( 'events' => $ov_events ), array( 'X-OptiVio-Signature' => str_repeat( 'a', 64 ) ) );
	fwrite( STDOUT, "bad signature: {$ov_code} {$ov_body}\n" ); // phpcs:ignore
}
