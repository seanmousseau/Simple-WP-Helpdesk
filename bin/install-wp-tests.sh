#!/usr/bin/env bash
#
# Bootstrap a WordPress test environment for the wp-phpunit integration suite.
#
#   - The WP test framework comes from the wp-phpunit/wp-phpunit composer package.
#   - WordPress core is downloaded once from wordpress.org, verified against a
#     pinned SHA-256 and cached under .cache/wp-core/<version>/ (git-ignored).
#   - The test database is dropped and recreated; wp-tests-config.php is written
#     to tests/Integration/ (git-ignored, mode 600).
#
# Usage:
#   bin/install-wp-tests.sh <db_name> <db_user> <db_pass> [db_host]
#
# Example:
#   bin/install-wp-tests.sh swh_phpunit_test root '' 127.0.0.1:3306
#
# db_host may be `host`, `host:port` or `[::1]:port`. The database name must
# match ^[A-Za-z0-9_]+$ and end in `_test`. The DB is DROPPED AND RECREATED.
#
# Environment overrides:
#   WP_CORE_DIR   use this WordPress directory instead of downloading
#   WP_TESTS_DIR  wp-phpunit framework (default: vendor/wp-phpunit/wp-phpunit)

set -euo pipefail

# Keep in step with the locked wp-phpunit/wp-phpunit version (a unit test checks).
WP_CORE_VERSION=6.9.12
# SHA-256 of wordpress-6.9.12.tar.gz, computed once after the archive matched
# the SHA-1 published at https://wordpress.org/wordpress-6.9.12.tar.gz.sha1.
WP_CORE_SHA256=9a3c0b04cb05186f6b2cad955bd6b0d709ea21985476c8ace425ffd336fcb513

if [ $# -lt 3 ]; then
    cat <<USAGE
Usage: $0 <db_name> <db_user> <db_pass> [db_host]

Example:
  $0 swh_phpunit_test root '' 127.0.0.1:3306
USAGE
    exit 2
fi

DB_NAME="$1"
DB_USER="$2"
DB_PASS="$3"
DB_HOST="${4:-127.0.0.1}"

# Refuse anything that is not clearly a throwaway test database, before any
# network or database access.
if ! [[ "${DB_NAME}" =~ ^[A-Za-z0-9_]+$ ]]; then
    echo "ERROR: database name '${DB_NAME}' may only contain letters, digits and underscores." >&2
    exit 2
fi
if [[ "${DB_NAME}" != *_test ]]; then
    echo "ERROR: database name '${DB_NAME}' must end in _test (this script DROPS the database)." >&2
    exit 2
fi

# Validate the port early (host, host:port or [::1]:port), before any network access.
DB_PORT_PART=""
if [[ "${DB_HOST}" =~ ^\[[^]]+\]:(.*)$ ]]; then
    DB_PORT_PART="${BASH_REMATCH[1]}"
elif [[ "${DB_HOST}" =~ ^[^:]+:(.*)$ ]]; then
    DB_PORT_PART="${BASH_REMATCH[1]}"
fi
if [ -n "${DB_PORT_PART}" ] && ! [[ "${DB_PORT_PART}" =~ ^[0-9]+$ ]]; then
    echo "ERROR: database port '${DB_PORT_PART}' in '${DB_HOST}' must be numeric." >&2
    exit 2
fi

REPO_ROOT="$( cd "$( dirname "${BASH_SOURCE[0]}" )/.." && pwd )"
WP_TESTS_DIR="${WP_TESTS_DIR:-${REPO_ROOT}/vendor/wp-phpunit/wp-phpunit}"

if [ ! -d "${WP_TESTS_DIR}" ]; then
    echo "ERROR: wp-phpunit not found at ${WP_TESTS_DIR}" >&2
    echo "  Run: composer install --dev" >&2
    exit 1
fi

sha256_of() {
    if command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$1" | cut -d' ' -f1
    else
        sha256sum "$1" | cut -d' ' -f1
    fi
}

download_core() {
    local dest="$1" tmp stage got
    tmp="$(mktemp -d)"
    # shellcheck disable=SC2064
    trap "rm -rf '${tmp}'" RETURN
    echo "→ Downloading WordPress ${WP_CORE_VERSION}"
    curl --fail --silent --show-error --location --proto '=https' --tlsv1.2 \
        --output "${tmp}/wordpress.tar.gz" \
        "https://wordpress.org/wordpress-${WP_CORE_VERSION}.tar.gz"
    got="$(sha256_of "${tmp}/wordpress.tar.gz")"
    if [ "${got}" != "${WP_CORE_SHA256}" ]; then
        rm -f "${tmp}/wordpress.tar.gz"
        echo "ERROR: SHA-256 mismatch for wordpress-${WP_CORE_VERSION}.tar.gz; not extracting." >&2
        echo "  expected: ${WP_CORE_SHA256}" >&2
        echo "  actual:   ${got}" >&2
        return 1
    fi
    stage="$(mktemp -d "$(dirname "${dest}")/.stage.XXXXXX")"
    if ! tar -xzf "${tmp}/wordpress.tar.gz" -C "${stage}" --strip-components=1; then
        rm -rf "${stage}"
        return 1
    fi
    printf '%s\n' "${WP_CORE_SHA256}" > "${stage}/.sha256-ok"
    rm -rf "${dest}"
    mv "${stage}" "${dest}"
}

if [ -n "${WP_CORE_DIR:-}" ]; then
    CORE_DIR="${WP_CORE_DIR%/}"
    if [ ! -f "${CORE_DIR}/wp-settings.php" ]; then
        echo "ERROR: WP_CORE_DIR=${CORE_DIR} does not look like a WordPress directory." >&2
        exit 1
    fi
else
    CORE_DIR="${REPO_ROOT}/.cache/wp-core/${WP_CORE_VERSION}"
    if [ "$(cat "${CORE_DIR}/.sha256-ok" 2>/dev/null || true)" = "${WP_CORE_SHA256}" ]; then
        echo "✓ Using cached WordPress ${WP_CORE_VERSION}"
    else
        mkdir -p "$(dirname "${CORE_DIR}")"
        download_core "${CORE_DIR}"
        echo "✓ WordPress ${WP_CORE_VERSION} verified and cached"
    fi
fi

# Write the config. Every value goes through var_export() so a quote, `$` or
# backslash in the password cannot break out of the string literal.
CONFIG_PATH="${REPO_ROOT}/tests/Integration/wp-tests-config.php"
# Never leave a half-written (password-bearing) temp file behind.
trap 'rm -f "${CONFIG_PATH}.tmp"' EXIT
(
    umask 077
    SWH_ABSPATH="${CORE_DIR}/" SWH_DB_NAME="${DB_NAME}" SWH_DB_USER="${DB_USER}" \
    SWH_DB_PASS="${DB_PASS}" SWH_DB_HOST="${DB_HOST}" \
    php -r '
        $e = static function ( $k ) { return var_export( (string) getenv( $k ), true ); };
        echo "<?php\n";
        echo "/**\n * Generated by bin/install-wp-tests.sh - DO NOT COMMIT.\n */\n\n";
        echo "define( \"ABSPATH\", " . $e( "SWH_ABSPATH" ) . " );\n";
        echo "define( \"WP_DEFAULT_THEME\", \"default\" );\n";
        echo "define( \"WP_HTTP_BLOCK_EXTERNAL\", true );\n\n";
        echo "define( \"WP_TESTS_DOMAIN\", \"example.org\" );\n";
        echo "define( \"WP_TESTS_EMAIL\", \"admin@example.org\" );\n";
        echo "define( \"WP_TESTS_TITLE\", \"Test Blog\" );\n";
        echo "define( \"WP_PHP_BINARY\", \"php\" );\n\n";
        echo "\$table_prefix = \"wptests_\";\n";
        echo "define( \"DB_NAME\", " . $e( "SWH_DB_NAME" ) . " );\n";
        echo "define( \"DB_USER\", " . $e( "SWH_DB_USER" ) . " );\n";
        echo "define( \"DB_PASSWORD\", " . $e( "SWH_DB_PASS" ) . " );\n";
        echo "define( \"DB_HOST\", " . $e( "SWH_DB_HOST" ) . " );\n";
        echo "define( \"DB_CHARSET\", \"utf8mb4\" );\n";
        echo "define( \"DB_COLLATE\", \"\" );\n";
    ' > "${CONFIG_PATH}.tmp"
    mv "${CONFIG_PATH}.tmp" "${CONFIG_PATH}"
)
chmod 600 "${CONFIG_PATH}"
echo "✓ Wrote ${CONFIG_PATH}"

# Recreate the database with mysqli. A failure here is fatal.
SWH_DB_NAME="${DB_NAME}" SWH_DB_USER="${DB_USER}" SWH_DB_PASS="${DB_PASS}" SWH_DB_HOST="${DB_HOST}" \
php -r '
    mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
    $host = (string) getenv( "SWH_DB_HOST" );
    $port = 3306;
    if ( preg_match( "/^\[([^\]]+)\](?::(\d+))?$/", $host, $m ) ) {
        $host = $m[1];
        $port = isset( $m[2] ) && "" !== $m[2] ? (int) $m[2] : 3306;
    } elseif ( 1 === substr_count( $host, ":" ) ) {
        list( $host, $p ) = explode( ":", $host );
        $port = "" !== $p ? (int) $p : 3306;
    }
    $name = (string) getenv( "SWH_DB_NAME" );
    if ( ! preg_match( "/^[A-Za-z0-9_]+$/", $name ) ) {
        fwrite( STDERR, "ERROR: invalid database name\n" );
        exit( 2 );
    }
    try {
        $db = new mysqli( $host, (string) getenv( "SWH_DB_USER" ), (string) getenv( "SWH_DB_PASS" ), "", $port );
        $db->query( "DROP DATABASE IF EXISTS `" . $name . "`" );
        $db->query( "CREATE DATABASE `" . $name . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
    } catch ( Throwable $e ) {
        fwrite( STDERR, "ERROR: could not provision database: " . $e->getMessage() . "\n" );
        exit( 1 );
    }
'
echo "✓ Recreated DB ${DB_NAME}"

echo ""
echo "✓ Integration test environment ready."
echo "  Run: make test-integration"
