<?php
/**
 * Sending one webhook delivery.
 *
 * @package   SugarCommerce\Webhooks
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Webhooks;

use SugarCommerce\Dates\Clock;
use SugarCommerce\Network\Remote\SafeUrl;
use SugarCommerce\Webhooks\Models\Attempt;

/**
 * One POST of a signed body to a receiver, and what came of it. The queue,
 * the retries and the endpoint's health stay with {@see Dispatcher}; this is
 * the part every sender writes the same way and gets wrong in the same
 * places:
 *
 * - **Signed at the moment of sending**, not when queued: a delivery that
 *   waited in the queue, or was retried two hours later, otherwise arrives
 *   older than the receiver's tolerance and is refused for something the
 *   receiver cannot see.
 * - **A timeout**, so one slow receiver cannot hold up everyone else's.
 * - **Never throws.** An address {@see SafeUrl} refuses, because it is
 *   somewhere inside the server's own network, is a failed attempt like any
 *   other -- to the person whose endpoint it is, it is one.
 *
 *   $attempt = $sender->send( $endpoint['url'], 'order.completed', $body, $endpoint['secret'] );
 *
 *   $attempt->sent;          // 2xx
 *   $attempt->status;        // 0 when nothing came back
 *   $attempt->error;         // why nothing came back
 *   $attempt->retry_after;   // seconds the receiver asked for, on a 429 or 503
 *
 * @since 1.0.0
 */
final class Sender {

	/**
	 * A sender, with the headers, timeout and redirect rule every delivery
	 * goes out with.
	 *
	 * @since 1.0.0
	 *
	 * @param SafeUrl $safe       The request, behind the private-network
	 *                            check.
	 * @param string  $header     Before `-Signature` and `-Event`.
	 * @param string  $user_agent Product/version. The site's address is
	 *                            added.
	 * @param int     $timeout    Seconds a receiver has to answer.
	 * @param int     $redirects  Redirects followed, each one checked.
	 * @param string  $prefix     Hooks are named from it; none without.
	 */
	public function __construct(
		private SafeUrl $safe = new SafeUrl(),
		private string $header = 'Webhook',
		private string $user_agent = '',
		private int $timeout = 10,
		private int $redirects = 0,
		private string $prefix = '',
	) {}

	/**
	 * Post one body, signed now.
	 *
	 * @since 1.0.0
	 *
	 * @param string          $url    The receiver.
	 * @param string          $type   The event type, for `{header}-Event`.
	 * @param string          $body   The JSON body, sent as it is.
	 * @param string|string[] $secret   The endpoint's signing secret, or
	 *                                  every one valid while it is rotated;
	 *                                  unsigned when empty.
	 * @param array           $endpoint The endpoint it is for, for
	 *                                  `{prefix}_webhook_headers`.
	 *
	 * @return Attempt
	 */
	public function send( string $url, string $type, string $body, #[\SensitiveParameter] string|array $secret, array $endpoint = [] ): Attempt {
		return Attempt::from_response(
			$this->safe->post(
				$url,
				[
					'headers' => $this->headers( $type, $body, $secret, $endpoint ),
					'body'    => $body,
					'timeout' => max( 1, $this->timeout ),
				],
				max( 0, $this->redirects )
			)
		);
	}

	/**
	 * The headers one delivery is sent with.
	 *
	 * `{prefix}_webhook_headers` is applied before the event and the
	 * signature are set, and a header it adds under either name -- in any
	 * case -- is dropped, so a filter adds headers and never replaces
	 * what a receiver checks the delivery by.
	 *
	 * @since 1.0.0
	 *
	 * @param string          $type     The event type.
	 * @param string          $body     The exact bytes being sent.
	 * @param string|string[] $secret   The endpoint's signing secret;
	 *                                  unsigned when empty.
	 * @param array           $endpoint The endpoint it is for.
	 *
	 * @return array<string, string>
	 */
	public function headers( string $type, string $body, #[\SensitiveParameter] string|array $secret, array $endpoint = [] ): array {
		$agent = '' !== $this->user_agent ? $this->user_agent : 'WordPress/' . get_bloginfo( 'version' );

		$headers = [
			'Content-Type' => 'application/json',
			'User-Agent'   => $agent . '; ' . home_url( '/' ),
		];

		if ( '' !== $this->prefix ) {
			/**
			 * Filter the headers an outgoing webhook is sent with.
			 *
			 * To add one -- a key the receiver's gateway asks for, a
			 * tenant id. Applied before `{header}-Event` and
			 * `{header}-Signature` are set, and either name added here is
			 * dropped: those are the delivery's own. Named
			 * `{prefix}_webhook_headers`.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, string> $headers  `Content-Type`, `User-Agent`.
			 * @param string                $type     The event type.
			 * @param array<string, mixed>  $endpoint The endpoint, without its secret: `id`, `url`, `events`.
			 */
			$filtered = apply_filters( $this->prefix . '_webhook_headers', $headers, $type, array_diff_key( $endpoint, [ 'secret' => true ] ) );
			$own      = [ strtolower( $this->header . '-Event' ), strtolower( $this->header . '-Signature' ) ];
			$headers  = [];

			foreach ( is_array( $filtered ) ? $filtered : [] as $name => $value ) {
				if ( is_string( $name ) && '' !== $name && is_scalar( $value ) && ! in_array( strtolower( $name ), $own, true ) ) {
					$headers[ $name ] = (string) $value;
				}
			}
		}

		$headers[ $this->header . '-Event' ] = $type;

		try {
			$headers[ $this->header . '-Signature' ] = Signature::sign( $body, $secret, Clock::time() );
		} catch ( \InvalidArgumentException $unsigned ) {
			// No secret: sent unsigned, as the endpoint was saved.
			unset( $unsigned );
		}

		return $headers;
	}
}
