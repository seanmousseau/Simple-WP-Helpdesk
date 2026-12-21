# tests/Integration/

Integration tests that run against a **real WordPress test installation**
via [wp-phpunit](https://packagist.org/packages/wp-phpunit/wp-phpunit).
Unlike `tests/Unit/` (which stubs WP functions via WP-Mock), tests here
exercise:

- The actual REST server (`rest_do_request`), including
  `permission_callback` enforcement
- Real auth state (`wp_set_current_user`, factory-created users, role
  hierarchy)
- Real database joins, `WP_Query` `meta_query` semantics, transient locks
- The full request lifecycle, response headers, and capability inheritance

This is the "PR 7" layer from the testing-overhaul migration plan
(`docs/internal/test-coverage-matrix.md`).

## What's in vs. what stays in `tests/Unit/`

| Goal | Suite |
|---|---|
| Pin a load-bearing source pattern (no WP needed) | `tests/Unit/Invariants/` |
| Assert a REST envelope shape under happy/error inputs | `tests/Unit/Rest/Contracts/` (mocked, fast) |
| Assert a controller method's pure logic with mocked WP fns | `tests/Unit/` |
| **Assert `permission_callback` rejects an unauthorised user** | `tests/Integration/Rest/` |
| **Assert real auth (cookie/app password) is honoured** | `tests/Integration/` |
| **Assert a `WP_Query` meta_query joins the right rows** | `tests/Integration/` |
| **Assert concurrent writes hit the optimistic-lock guard** | `tests/Integration/` on `DbTestCase` (see "Writing race tests") |

Mocked tests are still the bulk of the suite — they're fast and catch most
regressions. Integration tests cover the gap mocks structurally can't reach.

## Operator setup (one-time)

You need a local MySQL/MariaDB the test framework can throw away on every
run. **Never point at a real database** — the bootstrap drops it.

```bash
# 1. Install dev deps (gets wp-phpunit + yoast/phpunit-polyfills)
composer install --dev

# 2. Provision the test DB and the wp-tests-config.php
bin/install-wp-tests.sh <db_name> <db_user> <db_pass> [db_host]

# Example with a local MySQL on default port:
bin/install-wp-tests.sh swh_phpunit_test root '' 127.0.0.1:3306
```

The installer:

- Downloads WordPress core 6.9.12 from wordpress.org, checks it against a
  pinned SHA-256 and caches it in `.cache/wp-core/6.9.12/` (git-ignored). A
  mismatch deletes the download and exits 1 without extracting. Set
  `WP_CORE_DIR` to use an existing WordPress directory instead. Once verified,
  the extracted core is trusted through its `.sha256-ok` marker; delete
  `.cache/` to force a fresh verified download.
- Drops and recreates the test database. The name must match
  `^[A-Za-z0-9_]+$` and end in `_test`; any database failure exits non-zero.
  `db_host` may be `host`, `host:port` or `[::1]:port`.
- Writes `tests/Integration/wp-tests-config.php` (mode 600, **gitignored**,
  contains DB credentials, outbound HTTP blocked). Re-run the installer to
  regenerate.

## Running

```bash
make test-integration
```

Failure modes the target catches with clear messages:

- `wp-tests-config.php` missing → run `bin/install-wp-tests.sh` first
- `vendor/wp-phpunit/wp-phpunit` missing → run `composer install --dev`

Or invoke phpunit directly:

```bash
vendor/bin/phpunit --configuration phpunit-integration.xml
```

## Writing tests

```php
namespace SWH\Tests\Integration\Rest;

class MyTest extends \WP_UnitTestCase {
    public function test_something(): void {
        $admin = $this->factory()->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin );

        $request = new \WP_REST_Request( 'GET', '/swh/v1/tickets' );
        $response = rest_do_request( $request );

        $this->assertEquals( 200, $response->get_status() );
    }
}
```

Group integration tests with PHPDoc `@group integration` so they're
selectable independently if needed.

## Writing race tests

`SWH\Tests\Integration\Support\DbTestCase` (in `Support/DbTestCase.php`)
is the base class for tests that race plugin code against itself on a real
database. Its self-tests are in `Db/DbTestCaseTest.php`.

What changes compared with `WP_UnitTestCase`:

- **Writes commit for real.** The stock test case wraps each test in a
  transaction and rolls it back, and a second connection cannot see
  uncommitted rows. `DbTestCase` turns that off. In exchange, register every
  post you create with `track_post()`. `set_up()` snapshots every `swh_%`
  row of the options table (name, value, autoload). `tear_down()` deletes the
  tracked posts, puts the `swh_%` options back to that snapshot (it deletes
  the ones the test added and writes back the ones it changed or deleted, so
  the options `swh_activate()` created in the bootstrap survive), clears the
  option caches, restores table engines and closes the extra connections.
  Other committed rows (users, terms, untracked posts) are not cleaned up
  until the class ends.
- **Groups:** the base class carries `@group integration` and `@group db`,
  and PHPUnit 9 passes them on to subclasses. Repeat them on your class
  anyway so a reader can see them. The integration config runs only the
  `integration` group.

Two ways to race:

| Tool | Use it for | How it works |
|---|---|---|
| `interleave( $sql_regex, $other )` | Lost updates, compare-and-set, "B changes it between A's read and A's write" | Just before the next query on connection A that matches the regex, `$other` runs once as process B on a second connection (`on_second_connection()`). It is deterministic: no threads, no sleeps. If the pattern never matches, `tear_down()` fails the test and names the pattern. |
| `run_pair( 'Class::a', 'Class::b', $n, $reset, $args )` | Deadlocks and races that only appear under real parallelism | Two child PHP processes (`Support/race-child.php`) boot the same WordPress test install, each with its own connection. The parent releases them together with a `GET_LOCK` barrier. Sides must be public static methods named as strings, because closures cannot cross into another process. Arguments and return values go through JSON. A side that throws returns `array( 'error' => class, 'message' => ..., 'db_errno' => int )`. Each iteration has a deadline, `$this->race_timeout` (60 s by default): past it, both children are killed and the test fails. If the harness itself fails (a child cannot reach the barrier, or the side is not callable in the child), `run_pair()` throws. |

Other helpers: `second_wpdb()`, `connection( $name )` (a raw `mysqli`, for
example to hold a row lock while plugin code runs), `use_myisam( ...$tables )`
to prove a code path that has no transactions, `table_engine()`,
`skip_unless_innodb()`, `server_info()` and `unfired()`.

`db_errno` is the errno of the side's **last** query when it threw (or the code of a
`mysqli_sql_exception`). `$wpdb` does not throw on a database error, so a side that
retries or runs another query after the failure loses the errno. A side that has to
prove a deadlock (1213) or a lock wait timeout (1205) must read
`mysqli_errno( $wpdb->dbh )` straight after the failing query and return it.

A child boots like the parent's tests: the plugin, wp-phpunit's filters,
`MockPHPMailer` (so `wp_mail()` sends nothing), and the `WP_UnitTestCase` die
handler (so `wp_die()` throws `WPDieException`, which comes back as an error entry).

`on_second_connection()` gives process B an empty object cache and gives A's
cache back afterwards, as it was. This is what a real second process would
do: B's writes do not clear A's in-memory cache. Call `wp_cache_flush()`
before you read B's writes back through a cached API such as
`get_post_meta()`.

### Worked example: a compare-and-set raced through `interleave()`

```php
namespace SWH\Tests\Integration\Db;

use SWH\Tests\Integration\Support\DbTestCase;

/**
 * @group integration
 * @group db
 */
class CasRaceTest extends DbTestCase {
    public function test_a_compare_and_set_loses_a_race_it_must_lose(): void {
        global $wpdb;
        $post_id = $this->track_post( self::factory()->post->create() );
        add_post_meta( $post_id, 'swh_probe_version', '1' );

        // Process B bumps the version between A's read and A's write.
        $this->interleave(
            '/^UPDATE .*postmeta.*swh_probe_version/s',
            static function () use ( $post_id ) {
                global $wpdb; // Connection B here.
                $wpdb->update(
                    $wpdb->postmeta,
                    array( 'meta_value' => '2' ),
                    array( 'post_id' => $post_id, 'meta_key' => 'swh_probe_version' )
                );
            }
        );

        // Process A: read version 1, then compare-and-set 1 -> 2.
        $seen    = get_post_meta( $post_id, 'swh_probe_version', true );
        $changed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->postmeta} SET meta_value = %s
             WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
            (string) ( (int) $seen + 1 ), $post_id, 'swh_probe_version', $seen
        ) );

        $this->assertSame( 0, $changed, 'B won: A must see zero rows changed, not overwrite B.' );
    }
}
```

The same test runs in `Db/DbTestCaseTest.php`. In a real race test the two
sides are plugin code, for example the same `claim()` call on A and B.

## CI integration

The `integration` job in `.github/workflows/php-tests.yml` runs on pushes to main, dev and release branches, and pull requests into them, once per database: `mysql:8.0.46`, `mariadb:10.6.28` and
`mariadb:11.4.14` (service images pinned by exact tag). Each leg sets
`DB_MATRIX_VENDOR` (`mysql` or `mariadb`), runs `bin/install-wp-tests.sh
swh_phpunit_test root root 127.0.0.1:3306` and then `make test-integration`.
The verified WordPress core is cached under `.cache/wp-core`, keyed on the pinned
version and SHA-256. The three `integration (...)` checks are required checks
in branch protection. The test config blocks outbound HTTP, so a leg makes no
request except the core download on a cache miss.

To run the same suite locally without installing a database:

```bash
make test-integration-docker
```

It starts the compose `db` service (MySQL 8.0), runs the installer and the suite
inside `phptest`, and stops `db` afterwards only if it started it. Set
`WP_TESTS_SKIP_INSTALL=1` to make `make test-integration` skip its check for
`wp-tests-config.php` (for a config supplied some other way).

## Why not move ALL REST tests here?

Speed. The mocked Contract tests run in ~50ms — every PR pays that cost.
Integration tests run in ~30–60 seconds because they boot WordPress, install
the test DB schema, and create the test admin on every PHPUnit run. We pay
that cost only for the tests where mocking can't model the truth.
