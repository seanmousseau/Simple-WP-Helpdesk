<?php
/**
 * In-memory WordPress fake for tests that run a whole reply path (drawer,
 * portal, merge) against the real helpers.
 *
 * Every side effect is appended to `$this->events` in the order it happens, so
 * tests assert on what was recorded. Mockery `times` expectations are avoided on
 * purpose: an exhausted expectation falls through to any permissive stub for the
 * same function and silently passes.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use WP_Mock;

require_once __DIR__ . '/VersionWpdb.php';

/**
 * Thrown where WordPress would end the request (redirect, wp_die, JSON response).
 */
final class RequestEnded extends \RuntimeException {
	public string $how;
	public int $status;
	/** @var mixed */
	public $payload;
	/** Link offered on a wp_die() page, or ''. */
	public string $link;

	/**
	 * @param string $how     'redirect', 'die', 'json_success' or 'json_error'.
	 * @param mixed  $payload URL, message or JSON data.
	 * @param int    $status  HTTP status.
	 * @param string $link    Link offered on a wp_die() page.
	 */
	public function __construct( string $how, $payload, int $status, string $link = '' ) {
		parent::__construct( $how );
		$this->how     = $how;
		$this->payload = $payload;
		$this->status  = $status;
		$this->link    = $link;
	}
}

/**
 * An action that reports every call, whatever its arguments.
 *
 * `WP_Mock::onAction()->with()` silently ignores calls whose arguments were not
 * registered, so a test asserting "no event fired" could never fail.
 */
final class RecordingAction extends \WP_Mock\Action {
	/** @var callable(array<int, mixed>): void */
	private $recorder;

	/** @param callable(array<int, mixed>): void $recorder Receives the action's arguments. */
	public function __construct( string $name, callable $recorder ) {
		parent::__construct( $name );
		$this->recorder = $recorder;
	}

	/** @param array<int, mixed> $args */
	public function react( $args ) {
		( $this->recorder )( $args );
		parent::react( $args );
	}
}

trait ReplyPathHarness {

	/** @var array<int, array<string, mixed>> Post meta by post ID. */
	private array $post_meta = array();

	/** @var array<int, array<string, mixed>> Comment meta by comment ID. */
	private array $comment_meta = array();

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<int, array<int, mixed>> Ordered side effects: [ type, ...details ]. */
	private array $events = array();

	/** @var bool|callable(): bool When true, wp_insert_comment() returns false. */
	private $insert_fails = false;

	/** @var callable|null Runs when the post-meta cache is cleared, to change the ticket as another request would. */
	private $on_meta_cache_clear = null;

	/** @var callable(string): bool|null Called with the meta key: true makes update_comment_meta() fail (return false). */
	private $comment_meta_fails = null;

	/** @var array<int, int[]> Category term IDs per ticket, as wp_get_post_terms() returns them. */
	private array $terms = array();

	/** @var array<int, string> Post status per ticket, 'publish' when absent. */
	private array $post_status = array();

	/** When true, wp_delete_comment() fails. */
	private bool $delete_comment_fails = false;

	/** When true, wp_mail() returns false. */
	private bool $mail_fails = false;

	/** When true, versioned writes run in a transaction (the stand-in database answers its statements); off, they take the plain claim path. */
	private bool $use_transactions = false;

	/** A third-party listener on the deferred ticket actions (it may throw). */
	private ?\Closure $on_ticket_action = null;

	/** When set, wp_set_post_terms() throws it (a write that fails half way). */
	private ?\Throwable $set_terms_throws = null;

	private int $next_comment_id = 1001;

	/** @var array<int, array<string, mixed>> Arguments wp_insert_post() received, by new ID. */
	private array $inserted = array();

	/** Next ID wp_insert_post() hands out. */
	private int $next_post_id = 77;

	/** Counter for wp_generate_password(), so every token is distinct. */
	private int $next_token = 1;

	/** @var array<int, mixed>|null The $wpdb global from before fake_wordpress(), in a one-element list. */
	private ?array $saved_wpdb = null;

	/**
	 * Put the $wpdb global back after each test.
	 *
	 * @after
	 */
	public function restore_version_wpdb(): void {
		if ( null !== $this->saved_wpdb ) {
			if ( null === $this->saved_wpdb[0] ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $this->saved_wpdb[0];
			}
			$this->saved_wpdb = null;
		}
	}

	/** Load the real plugin files before any same-named stub can be registered. */
	private function load_reply_path_files(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'includes/ticket-update-fields.php';
		require_once SWH_PLUGIN_DIR . 'includes/insert-helpdesk-reply.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketTransaction.php';
	}

	/**
	 * @param array<int, array<string, mixed>> $tickets Post meta per ticket ID.
	 */
	private function fake_wordpress( array $tickets ): void {
		$this->post_meta    = $tickets;
		$this->comment_meta = array();
		$this->events       = array();
		$this->insert_fails = false;
		$this->on_meta_cache_clear = null;
		$this->comment_meta_fails = null;
		$this->terms        = array();
		$this->delete_comment_fails = false;
		$this->post_status  = array();
		$this->next_post_id = 77;
		$this->next_token   = 1;
		$this->inserted     = array();
		$this->mail_fails   = false;
		$this->use_transactions = false;
		$this->set_terms_throws = null;
		$this->new_request();
		$this->options      = array( 'swh_settings_email' => array( 'email_format' => 'text' ), 'admin_email' => 'admin@example.com' );

		$stubs = array(
			'get_post'              => fn( $id = 0 ) => isset( $this->post_meta[ $id ] )
				? new \WP_Post( array( 'ID' => (int) $id, 'post_type' => 'helpdesk_ticket', 'post_title' => $this->inserted[ $id ]['post_title'] ?? 'Subject', 'post_content' => $this->inserted[ $id ]['post_content'] ?? 'Body' ) )
				: null,
			'get_post_meta'         => fn( $id, $key = '', $single = false ) => $this->post_meta[ $id ][ $key ] ?? '',
			'wp_cache_delete'       => function ( $id, $group = '' ) {
				if ( 'post_meta' === $group && is_callable( $this->on_meta_cache_clear ) ) {
					( $this->on_meta_cache_clear )( $id );
				}
				return true;
			},
			// Seeding the version row is not a bump, so it leaves no 'post_meta' event.
			'add_post_meta'         => function ( $id, $key, $value, $unique = false ) {
				if ( $unique && isset( $this->post_meta[ $id ][ $key ] ) ) {
					return false;
				}
				$this->post_meta[ $id ][ $key ] = $value;
				return true;
			},
			'update_post_meta'      => function ( $id, $key, $value ) {
				$this->post_meta[ $id ][ $key ] = $value;
				$this->events[]                 = array( 'post_meta', $id, $key, $value );
				return true;
			},
			'delete_post_meta'      => function ( $id, $key ) {
				unset( $this->post_meta[ $id ][ $key ] );
				$this->events[] = array( 'delete_post_meta', $id, $key );
				return true;
			},
			'get_comment_meta'      => fn( $id, $key = '', $single = false ) => $this->comment_meta[ $id ][ $key ] ?? '',
			'metadata_exists'       => fn( $type, $id, $key ) => array_key_exists( $key, 'post' === $type ? ( $this->post_meta[ $id ] ?? array() ) : ( $this->comment_meta[ $id ] ?? array() ) ),
			'update_comment_meta'   => function ( $id, $key, $value ) {
				if ( null !== $this->comment_meta_fails && ( $this->comment_meta_fails )( $key ) ) {
					return false;
				}
				$this->comment_meta[ $id ][ $key ] = $value;
				return true;
			},
			'wp_insert_comment'     => function ( $args ) {
				if ( is_callable( $this->insert_fails ) ? ( $this->insert_fails )() : $this->insert_fails ) {
					return false;
				}
				$id             = $this->next_comment_id++;
				$this->events[] = array( 'insert', $id, $args );
				return $id;
			},
			'wp_delete_comment'     => function ( $id, $force = false ) {
				$this->events[] = array( 'delete_comment', $id, $force );
				if ( $this->delete_comment_fails ) {
					return false;
				}
				unset( $this->comment_meta[ $id ] );
				return true;
			},
			'delete_transient'      => function ( $key ) {
				$this->events[] = array( 'delete_transient', $key );
				return true;
			},
			'get_option'            => function ( $key, $fallback = false ) {
				// Email templates: the subject is its own option key and the body
				// exposes the data the client or admin would see.
				if ( 1 === preg_match( '/^swh_em_.+_sub$/', $key ) ) {
					return $key;
				}
				if ( 1 === preg_match( '/^swh_em_.+_body$/', $key ) ) {
					return 'status={status};message={message}';
				}
				return $this->options[ $key ] ?? $fallback;
			},
			'update_option'         => function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			},
			'delete_option'         => function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			},
			'wp_mail'               => function ( $to, $subject, $body ) {
				$this->events[] = array( 'mail', $to, $subject, $body );
				return ! $this->mail_fails;
			},
			// Like core: entity-normalises `&` and a lone `>`, strips <script>.
			'wp_kses_post'          => fn( $v ) => (string) preg_replace(
				array( '#<script.*?</script>#is', '/&(?!(?:amp|lt|gt|quot|#\d+);)/', '/(?<![a-z\/"])>/i' ),
				array( '', '&amp;', '&gt;' ),
				(string) $v
			),
			'sanitize_textarea_field' => fn( $v ) => trim( strip_tags( (string) $v ) ),
			'sanitize_text_field'   => fn( $v ) => trim( strip_tags( (string) $v ) ),
			'sanitize_email'        => fn( $v ) => trim( (string) $v ),
			'wp_unslash'            => fn( $v ) => $v,
			'get_userdata'          => fn( $id ) => (object) array( 'display_name' => 'Tech', 'user_email' => 'tech@example.com' ),
			'wp_get_current_user'   => fn() => (object) array( 'ID' => 7, 'display_name' => 'Tech', 'user_email' => 'tech@example.com' ),
			'get_current_user_id'   => fn() => 7,
			'user_can'              => fn() => true,
			'current_user_can'      => fn() => true,
			'get_comments'          => fn() => array(),
			'wp_get_post_terms'     => fn( $id = 0 ) => $this->terms[ $id ] ?? array(),
			'apply_filters_deprecated' => fn( $tag, $args ) => $args[0],
			'has_filter'            => fn() => false,
			'wp_installing'         => fn() => ! $this->use_transactions,
			'do_action_ref_array'   => function ( $tag, $args ) {
				do_action( $tag, ...$args );
				if ( null !== $this->on_ticket_action ) {
					( $this->on_ticket_action )( $tag, $args );
				}
			},
			'get_post_status'       => fn( $id = 0 ) => $this->post_status[ $id ] ?? 'publish',
			'get_post_type'         => fn( $id = 0 ) => isset( $this->post_meta[ $id ] ) ? 'helpdesk_ticket' : false,
			'admin_url'             => fn( $path = '' ) => 'https://example.com/wp-admin/' . $path,
			'site_url'              => fn( $path = '' ) => 'https://example.com' . $path,
			'add_query_arg'         => fn( $args, $url ) => $url . '?' . http_build_query( $args ),
			'wp_parse_url'          => fn( $url, $component = -1 ) => parse_url( $url, $component ),
			'trailingslashit'       => fn( $path ) => rtrim( (string) $path, '/' ) . '/',
			'remove_filter'         => fn() => true,
			'wp_mkdir_p'            => fn() => true,
			'wp_upload_dir'         => fn() => $this->upload_dirs(),
			'wp_get_upload_dir'     => fn() => $this->upload_dirs(),
			// The file lookup (swh_file_search_dirs) asks; these suites are single-site.
			'is_multisite'          => fn() => false,
			// The URL comes from the plugin's real upload_dir filter callback.
			'wp_handle_upload'      => function ( $file ) {
				if ( 0 !== $file['error'] || ! str_ends_with( $file['name'], '.txt' ) ) {
					return array( 'error' => 'refused' );
				}
				$dirs = swh_custom_upload_dir( $this->upload_dirs() );
				$name = str_replace( ' ', '-', $file['name'] );
				$url  = $dirs['url'] . '/' . $name;
				touch( $dirs['path'] . '/' . $name );
				$this->events[] = array( 'upload', $url );
				return array( 'url' => $url, 'file' => $dirs['path'] . '/' . $name, 'type' => $file['type'] );
			},
			'wp_delete_file'        => function ( $path ) {
				$this->events[] = array( 'delete_file', basename( $path ) );
				unlink( $path );
			},
			'wp_max_upload_size'    => fn() => 64 * 1048576,
			// A CAPTCHA provider that accepts only the answer "good".
			'wp_remote_post'        => function ( $url, $args = array() ) {
				$this->events[] = array( 'http', $url );
				return array( 'body' => (string) json_encode( array( 'success' => 'good' === ( $args['body']['response'] ?? '' ) ) ) );
			},
			'wp_remote_retrieve_body' => fn( $response ) => $response['body'],
			'wp_json_encode'        => fn( $v ) => json_encode( $v ),
			'wp_verify_nonce'       => fn() => true,
			// Ticket creation: the form page is the post being rendered (no argument).
			'get_permalink'         => fn( $id = 0 ) => 0 === $id ? 'https://example.com/form/' : 'https://example.com/portal-' . $id . '/',
			'wp_generate_password'  => fn() => 'tok-' . ( $this->next_token++ ),
			'wp_is_post_revision'   => fn() => false,
			'wp_set_post_terms'     => function ( $id, $tags = array(), $taxonomy = '', $append = false ) {
				if ( null !== $this->set_terms_throws ) {
					throw $this->set_terms_throws;
				}
				// A term ID is a stable number per name, so the same tags give the same IDs.
				$ids             = array_map( static fn( $t ) => abs( crc32( (string) $t ) ), (array) $tags );
				$this->terms[ $id ] = array_values( array_unique( $append ? array_merge( $this->terms[ $id ] ?? array(), $ids ) : $ids ) );
				return $this->terms[ $id ];
			},
			'wp_insert_post'        => function ( $args ) {
				$id                     = $this->next_post_id++;
				$this->post_meta[ $id ] = array();
				$this->inserted[ $id ]  = $args;
				return $id;
			},
			// Like core, deleting a post removes its meta.
			'wp_delete_post'        => function ( $id ) {
				unset( $this->post_meta[ $id ] );
				$this->events[] = array( 'delete_post', $id );
				return true;
			},
			'is_wp_error'           => fn( $v ) => $v instanceof \WP_Error,
			'wp_safe_redirect'      => function ( $url ) {
				throw new RequestEnded( 'redirect', $url, 302 );
			},
			'wp_die'                => function ( $message = '', $title = '', $args = array() ) {
				// Like core, an integer in place of the title is the status.
				$args = is_int( $title ) ? array( 'response' => $title ) : $args;
				throw new RequestEnded( 'die', $message, (int) ( $args['response'] ?? 500 ), $args['link_url'] ?? '' );
			},
			'wp_send_json_success'  => function ( $data = null, $status = 200 ) {
				throw new RequestEnded( 'json_success', $data, (int) $status );
			},
			'wp_send_json_error'    => function ( $data = null, $status = 200 ) {
				throw new RequestEnded( 'json_error', $data, (int) $status );
			},
		);
		foreach ( $stubs as $name => $callback ) {
			WP_Mock::userFunction( $name, array( 'return' => $callback ) );
		}
		// TicketVersion changes the version in one SQL statement; apply it to this store, as a bump event.
		$this->saved_wpdb ??= array( $GLOBALS['wpdb'] ?? null );
		$GLOBALS['wpdb']  = new VersionWpdb(
			function ( int $id, ?string $expected ): int {
				if ( ! isset( $this->post_meta[ $id ]['_swh_version'] ) || ( null !== $expected && (string) $this->post_meta[ $id ]['_swh_version'] !== $expected ) ) {
					return 0;
				}
				$next                                  = (int) $this->post_meta[ $id ]['_swh_version'] + 1;
				$this->post_meta[ $id ]['_swh_version'] = $next;
				$this->events[]                        = array( 'post_meta', $id, '_swh_version', $next );
				return 1;
			}
		);
		$this->record_actions();
		if ( ! is_dir( sys_get_temp_dir() . '/swh-helpdesk' ) ) {
			mkdir( sys_get_temp_dir() . '/swh-helpdesk', 0755, true );
		}
		if ( ! function_exists( 'absint' ) ) {
			require_once dirname( __DIR__ ) . '/Unit/_csat_absint_stub.php';
		}
	}

	/** Forget per-request state, as a new PHP process would. */
	private function new_request(): void {
		unset( $GLOBALS['_swh_held_rate_limits'] );
		if ( class_exists( '\\SWH\\Concurrency\\TicketVersion' ) ) {
			\SWH\Concurrency\TicketVersion::forget_claims();
		}
	}

	/** @return array<string, string> */
	private function upload_dirs(): array {
		return array(
			'basedir' => sys_get_temp_dir(),
			'baseurl' => 'https://example.com/wp-content/uploads',
			'subdir'  => '/2026/12',
			'path'    => sys_get_temp_dir() . '/2026/12',
			'url'     => 'https://example.com/wp-content/uploads/2026/12',
		);
	}

	/**
	 * Record every lifecycle action, whatever its arguments. WP_Mock flushes its
	 * actions in tearDown(), so this lasts for one test.
	 */
	private function record_actions(): void {
		$manager = ( new \ReflectionClass( WP_Mock::class ) )->getProperty( 'event_manager' );
		$actions = new \ReflectionProperty( \WP_Mock\EventManager::class, 'actions' );

		$recorders = array( 'swh_ticket_replied' => fn( array $args ) => $this->record_replied( ...$args ) );
		foreach ( array( 'swh_ticket_status_changed', 'swh_ticket_closed', 'swh_ticket_reopened', 'swh_ticket_assigned', 'swh_ticket_created' ) as $name ) {
			$recorders[ $name ] = function ( array $args ) use ( $name ): void {
				$this->events[] = array( 'action', $name, $args );
			};
		}
		$recording = array();
		foreach ( $recorders as $name => $recorder ) {
			$recording[ $name ] = new RecordingAction( $name, $recorder );
		}
		$actions->setValue( $manager->getValue(), $recording );
	}

	/**
	 * Record swh_ticket_replied with the comment meta a listener would see. The meta
	 * is empty when the comment was not saved on that ticket.
	 *
	 * @param mixed $ticket_id  First action argument.
	 * @param mixed $comment_id Second action argument.
	 * @param mixed $is_staff   Third action argument.
	 */
	private function record_replied( $ticket_id = null, $comment_id = null, $is_staff = null ): void {
		$meta = array();
		foreach ( $this->events_of( 'insert' ) as $insert ) {
			if ( $comment_id === $insert[1] && $ticket_id === $insert[2]['comment_post_ID'] ) {
				$meta = $this->comment_meta[ $comment_id ] ?? array();
			}
		}
		$this->events[] = array( 'replied', $ticket_id, $is_staff, $meta, $comment_id );
	}

	/**
	 * A `$_FILES` sub-array holding one small text file.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	private function one_file( string $name = 'My File.txt' ): array {
		return array(
			'name'     => array( $name ),
			'type'     => array( 'text/plain' ),
			'tmp_name' => array( '/tmp/phpXXXX' ),
			'error'    => array( 0 ),
			'size'     => array( 100 ),
		);
	}

	/** @return array<int, array<int, mixed>> */
	private function events_of( string $type ): array {
		return array_values( array_filter( $this->events, fn( $e ) => $type === $e[0] ) );
	}

	/** @return string[] "recipient subject-key" for each email, in order. */
	private function mails(): array {
		return array_map( fn( $e ) => $e[1] . ' ' . $e[2], $this->events_of( 'mail' ) );
	}

	private function version_bumps( int $ticket_id ): int {
		return count( array_filter( $this->events, fn( $e ) => 'post_meta' === $e[0] && $ticket_id === $e[1] && '_swh_version' === $e[2] ) );
	}

	/** Position of the first matching event, or -1. */
	private function position( string $type, string $meta_key = '' ): int {
		foreach ( $this->events as $i => $e ) {
			if ( $type === $e[0] && ( '' === $meta_key || $meta_key === $e[2] ) ) {
				return $i;
			}
		}
		return -1;
	}
}
