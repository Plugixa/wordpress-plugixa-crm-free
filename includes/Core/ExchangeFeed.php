<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Core;

use DOMDocument;
use DOMElement;
use PlugixaCrm\Core\Integrations\HttpClient;
use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the rate table current from the European Central Bank's daily reference rates.
 *
 * OFF UNTIL AN ADMINISTRATOR SWITCHES IT ON. It is an outbound connection to a third party, which
 * wordpress.org's guideline 7 wants consented to and the readme's `== External services ==` discloses.
 * With the switch off this class schedules nothing and contacts nothing.
 *
 * WHY THE ECB. It is official, free, needs no key or account, and receives nothing but an ordinary GET:
 * no site data, no customer data. It publishes once each TARGET working day at about 16:00 Frankfurt
 * time and prices every currency in {@see Settings::CURRENCIES}. A commercial feed would be fresher by
 * the minute, which a CRM has no use for, and would bring a key, terms and a bill.
 *
 * WHAT IT WRITES IS THE SAME TABLE A PERSON TYPES INTO, through {@see Settings::save()}. So a fetch is,
 * to everything downstream, indistinguishable from somebody entering the numbers: the same sanitiser,
 * the same rule that the system currency is never stored, and the same
 * `plugixa_crm_currency_rates_changed` signal that re-prices open deals.
 *
 * THREE RULES DECIDE WHAT A FETCH MAY TOUCH:
 *
 *  - **A pinned currency keeps its own rate.** Some businesses invoice at a contracted rate, and a feed
 *    that overwrote it every afternoon would be a feed they had to switch off.
 *  - **A currency the feed stopped pricing keeps its last rate.** The ECB suspended the rouble in 2022.
 *    A rate that goes stale is visible on the screen; a rate that silently becomes 1.0 is a pipeline
 *    that is wrong by a factor of ninety.
 *  - **A failed fetch changes nothing.** The error is recorded for the screen to show, and yesterday's
 *    rates stand. Nothing here ever writes a blank or a zero.
 */
final class ExchangeFeed {

	public const URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';

	public const HOOK = 'plugixa_crm_fetch_currency_rates';

	/** When the last fetch happened and what it found. Kept out of the settings, which a person edits. */
	public const META = 'plugixa_crm_currency_rates_meta';

	/**
	 * Seconds after midnight UTC. 15:30 UTC is 16:30 in a Frankfurt winter and 17:30 in its summer, so it
	 * lands after the 16:00 publication in both. A time in Frankfurt's own zone would drift an hour either
	 * side twice a year, because WordPress repeats a `daily` event every 86,400 seconds and knows no DST.
	 */
	private const RUN_AT = 15 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS;

	/** The daily file is about 1.5 KB. Anything a hundred times that is not the file. */
	private const MAX_BYTES = 200000;

	public function __construct( private readonly HttpClient $http ) {}

	public function register_hooks(): void {
		// ON `init`, like every other schedule in the plugin: scheduling reads `wp_get_schedules()`, whose
		// labels are translated, and before `init` that is a "translation loading was triggered too early".
		add_action( 'init', array( $this, 'sync_schedule' ) );

		// And again on every save, so switching the feed off takes the event with it immediately rather
		// than leaving one more fetch queued for tomorrow afternoon.
		add_action( 'plugixa_crm_settings_saved', array( $this, 'sync_schedule' ) );

		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule the daily fetch while the switch is on, and unschedule it while it is off.
	 */
	public function sync_schedule(): void {
		$scheduled = wp_next_scheduled( self::HOOK );

		if ( self::enabled() && false === $scheduled ) {
			wp_schedule_event( self::next_run( time() ), 'daily', self::HOOK );
		} elseif ( ! self::enabled() && false !== $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * The cron callback.
	 *
	 * Wrapped because WP-Cron runs every due event in one request: an uncaught failure here would take
	 * the reminders and the mail queue scheduled behind it down too.
	 */
	public function run(): void {
		// The event can outlive the switch by one request: it was already due when the save landed.
		if ( ! self::enabled() ) {
			return;
		}

		try {
			$this->refresh();
		} catch ( Throwable $e ) {
			self::record_error( $e->getMessage() );
		}
	}

	/**
	 * Fetch today's rates and store them.
	 *
	 * @return array<string, float>|WP_Error The rate table as saved, or why nothing changed.
	 */
	public function refresh(): array|WP_Error {
		$fetched = $this->fetch();

		if ( $fetched instanceof WP_Error ) {
			self::record_error( $fetched->get_error_message() );

			return $fetched;
		}

		$system    = Settings::currency();
		$converted = self::convert( $fetched['rates'], $system );

		if ( array() === $converted ) {
			$error = new WP_Error(
				'plugixa_crm_rates_unpriced',
				/* translators: %s: a currency code, such as USD. */
				sprintf( __( 'The European Central Bank does not publish a rate for %s, so no rates could be worked out against it.', 'plugixa-crm' ), $system )
			);

			self::record_error( $error->get_error_message() );

			return $error;
		}

		$stored = Settings::currency_rates();
		$merged = array_merge( $stored, $converted );

		foreach ( (array) Settings::get( 'currency_rates_pinned', array() ) as $code ) {
			if ( isset( $stored[ $code ] ) ) {
				$merged[ $code ] = $stored[ $code ];
			}
		}

		$saved = Settings::save( array( 'currency_rates' => $merged ) );

		update_option(
			self::META,
			array(
				'rates_date'    => $fetched['date'],
				'fetched_at'    => gmdate( 'Y-m-d H:i:s' ),
				'covered'       => array_keys( $converted ),
				'last_error'    => '',
				'last_error_at' => '',
			)
		);

		return (array) $saved['currency_rates'];
	}

	/**
	 * What the screen needs to say how current the rates are.
	 *
	 * Times are UTC in the same `Y-m-d H:i:s` shape as every audit stamp, so the app formats them with
	 * the helper it already has. `rates_date` is the ECB's own calendar date and is not a time at all.
	 *
	 * @return array{enabled: bool, source: string, rates_date: string, fetched_at: string, covered: list<string>, last_error: string, last_error_at: string, next_run: string}
	 */
	public static function status(): array {
		$meta = (array) get_option( self::META, array() );
		$next = wp_next_scheduled( self::HOOK );

		return array(
			'enabled'       => self::enabled(),
			'source'        => __( 'European Central Bank', 'plugixa-crm' ),
			'rates_date'    => (string) ( $meta['rates_date'] ?? '' ),
			'fetched_at'    => (string) ( $meta['fetched_at'] ?? '' ),
			'covered'       => array_values( array_map( 'strval', (array) ( $meta['covered'] ?? array() ) ) ),
			'last_error'    => (string) ( $meta['last_error'] ?? '' ),
			'last_error_at' => (string) ( $meta['last_error_at'] ?? '' ),
			'next_run'      => false === $next ? '' : gmdate( 'Y-m-d H:i:s', (int) $next ),
		);
	}

	/**
	 * Read the ECB's XML.
	 *
	 * ALL OR NOTHING FOR THE CURRENCIES THE CRM USES. A rate that is missing, zero, negative or not a
	 * number refuses the whole answer rather than being skipped, because a skipped rate is kept at its
	 * old value next to fresh ones and nobody would know which was which. Currencies the CRM does not
	 * offer are ignored, whatever they hold.
	 *
	 * @param string $xml The response body.
	 *
	 * @return array{date: string, rates: array<string, float>}|WP_Error Rates are units per ONE EURO.
	 */
	public static function parse( string $xml ): array|WP_Error {
		$refused = new WP_Error(
			'plugixa_crm_rates_unreadable',
			__( 'The European Central Bank sent something that is not its rate table. The rates were left as they were.', 'plugixa-crm' )
		);

		if ( '' === trim( $xml ) || strlen( $xml ) > self::MAX_BYTES || ! class_exists( DOMDocument::class ) ) {
			return $refused;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new DOMDocument();
		$loaded   = $document->loadXML( $xml, LIBXML_NONET );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		// The real file has no DOCTYPE. One that arrives with a DOCTYPE is carrying entity declarations,
		// and there is no reason to let a parser expand them.
		if ( ! $loaded || null !== $document->doctype ) {
			return $refused;
		}

		$day = null;

		foreach ( $document->getElementsByTagName( 'Cube' ) as $cube ) {
			if ( $cube instanceof DOMElement && $cube->hasAttribute( 'time' ) ) {
				$day = $cube;
				break;
			}
		}

		$date  = null === $day ? '' : $day->getAttribute( 'time' );
		$parts = array_map( 'intval', explode( '-', $date ) );

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! checkdate( $parts[1], $parts[2], $parts[0] ) ) {
			return $refused;
		}

		$rates = array();

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property name.
		foreach ( $day->childNodes as $cube ) {
			if ( ! $cube instanceof DOMElement || ! $cube->hasAttribute( 'currency' ) ) {
				continue;
			}

			$code = strtoupper( $cube->getAttribute( 'currency' ) );

			if ( ! in_array( $code, Settings::CURRENCIES, true ) ) {
				continue;
			}

			$raw  = trim( $cube->getAttribute( 'rate' ) );
			$rate = is_numeric( $raw ) ? (float) $raw : 0.0;

			if ( ! is_finite( $rate ) || $rate <= 0.0 ) {
				return $refused;
			}

			$rates[ $code ] = $rate;
		}

		if ( array() === $rates ) {
			return $refused;
		}

		return array(
			'date'  => $date,
			'rates' => $rates,
		);
	}

	/**
	 * Turn "units per euro" into the CRM's direction: units of the SYSTEM currency one unit of X buys.
	 *
	 * The ECB quotes everything against the euro, so any other base is a cross rate: if one euro is 1.1367
	 * dollars and 0.85986 pounds, one pound is 1.1367 / 0.85986 dollars. The euro itself is 1.
	 *
	 * Six significant figures, which is what the ECB publishes. Six DECIMAL places would keep only four
	 * figures of a yen priced in dollars.
	 *
	 * @param array<string, float> $per_euro Units of each currency one euro buys.
	 * @param string               $system   The system currency.
	 *
	 * @return array<string, float> Empty when the feed does not price the system currency.
	 */
	public static function convert( array $per_euro, string $system ): array {
		$per_euro['EUR'] = 1.0;

		$pivot = (float) ( $per_euro[ $system ] ?? 0.0 );

		if ( $pivot <= 0.0 ) {
			return array();
		}

		$rates = array();

		foreach ( $per_euro as $code => $rate ) {
			if ( $code === $system || ! in_array( $code, Settings::CURRENCIES, true ) || $rate <= 0.0 ) {
				continue;
			}

			$rates[ $code ] = (float) sprintf( '%.6G', $pivot / $rate );
		}

		return $rates;
	}

	/**
	 * The next 15:30 UTC after a moment.
	 *
	 * @param int $now A Unix timestamp.
	 */
	public static function next_run( int $now ): int {
		$today = $now - ( $now % DAY_IN_SECONDS ) + self::RUN_AT;

		return $today > $now ? $today : $today + DAY_IN_SECONDS;
	}

	/**
	 * Whether an administrator has switched the feed on.
	 */
	public static function enabled(): bool {
		return true === Settings::get( 'currency_rates_auto', false );
	}

	/**
	 * Download and read the file.
	 *
	 * @return array{date: string, rates: array<string, float>}|WP_Error
	 */
	private function fetch(): array|WP_Error {
		$response = $this->http->get( self::URL, array( 'Accept' => 'application/xml, text/xml' ) );

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		if ( 200 !== $response['status'] ) {
			return new WP_Error(
				'plugixa_crm_rates_http',
				/* translators: %d: an HTTP status code, such as 503. */
				sprintf( __( 'The European Central Bank answered with HTTP %d. The rates were left as they were.', 'plugixa-crm' ), $response['status'] )
			);
		}

		return self::parse( $response['body'] );
	}

	/**
	 * Remember why the last attempt failed, keeping what the last success found.
	 *
	 * @param string $message Shown to an administrator as-is.
	 */
	private static function record_error( string $message ): void {
		$meta = (array) get_option( self::META, array() );

		$meta['last_error']    = $message;
		$meta['last_error_at'] = gmdate( 'Y-m-d H:i:s' );

		update_option( self::META, $meta );
	}
}
