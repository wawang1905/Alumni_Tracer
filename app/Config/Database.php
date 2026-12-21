<?php

namespace Config;

use CodeIgniter\Database\Config;

/**
 * Database Configuration
 */
class Database extends Config
{
    /**
     * The directory that holds the Migrations and Seeds directories.
     */
    public string $filesPath = APPPATH . 'Database' . DIRECTORY_SEPARATOR;

    /**
     * Lets you choose which connection group to use if no other is specified.
     */
    public string $defaultGroup = 'default';

    /**
     * The default database connection.
     *
     * @var array<string, mixed>
     */
    public array $default = [
        'DSN'          => '',
        'hostname'     => 'aws-0-ap-southeast-1.pooler.supabase.com',
        'username'     => 'postgres.vvivqnuewakbfrkhxloz',
        'password'     => '',
        'database'     => 'postgres',
        'schema'       => 'public',
        'DBDriver'     => 'Postgre',
        'DBPrefix'     => '',
        'pConnect'     => false,
        'DBDebug'      => ENVIRONMENT !== 'production',
        'charset'      => 'utf8',
        'DBCollat'     => '',
        'swapPre'      => '',
        'encrypt'      => false,
        'compress'     => false,
        'strictOn'     => false,
        'failover'     => [],
        'port'         => 5432,
        'numberNative' => false,
        'foundRows'    => false,
        'sslmode'      => 'require',
        'dateFormat'   => [
            'date'     => 'Y-m-d',
            'datetime' => 'Y-m-d H:i:s',
            'time'     => 'H:i:s',
        ],
    ];

    //    /**
    //     * Sample database connection for SQLite3.
    //     *
    //     * @var array<string, mixed>
    //     */
    //    public array $default = [
    //        'database'    => 'database.db',
    //        'DBDriver'    => 'SQLite3',
    //        'DBPrefix'    => '',
    //        'DBDebug'     => true,
    //        'swapPre'     => '',
    //        'failover'    => [],
    //        'foreignKeys' => true,
    //        'busyTimeout' => 1000,
    //        'synchronous' => null,
    //        'dateFormat'  => [
    //            'date'     => 'Y-m-d',
    //            'datetime' => 'Y-m-d H:i:s',
    //            'time'     => 'H:i:s',
    //        ],
    //    ];

    //    /**
    //     * Sample database connection for Postgre.
    //     *
    //     * @var array<string, mixed>
    //     */
    //    public array $default = [
    //        'DSN'        => '',
    //        'hostname'   => 'localhost',
    //        'username'   => 'root',
    //        'password'   => 'root',
    //        'database'   => 'ci4',
    //        'schema'     => 'public',
    //        'DBDriver'   => 'Postgre',
    //        'DBPrefix'   => '',
    //        'pConnect'   => false,
    //        'DBDebug'    => true,
    //        'charset'    => 'utf8',
    //        'swapPre'    => '',
    //        'failover'   => [],
    //        'port'       => 5432,
    //        'dateFormat' => [
    //            'date'     => 'Y-m-d',
    //            'datetime' => 'Y-m-d H:i:s',
    //            'time'     => 'H:i:s',
    //        ],
    //    ];

    //    /**
    //     * Sample database connection for SQLSRV.
    //     *
    //     * @var array<string, mixed>
    //     */
    //    public array $default = [
    //        'DSN'        => '',
    //        'hostname'   => 'localhost',
    //        'username'   => 'root',
    //        'password'   => 'root',
    //        'database'   => 'ci4',
    //        'schema'     => 'dbo',
    //        'DBDriver'   => 'SQLSRV',
    //        'DBPrefix'   => '',
    //        'pConnect'   => false,
    //        'DBDebug'    => true,
    //        'charset'    => 'utf8',
    //        'swapPre'    => '',
    //        'encrypt'    => false,
    //        'failover'   => [],
    //        'port'       => 1433,
    //        'dateFormat' => [
    //            'date'     => 'Y-m-d',
    //            'datetime' => 'Y-m-d H:i:s',
    //            'time'     => 'H:i:s',
    //        ],
    //    ];

    //    /**
    //     * Sample database connection for OCI8.
    //     *
    //     * You may need the following environment variables:
    //     *   NLS_LANG                = 'AMERICAN_AMERICA.UTF8'
    //     *   NLS_DATE_FORMAT         = 'YYYY-MM-DD HH24:MI:SS'
    //     *   NLS_TIMESTAMP_FORMAT    = 'YYYY-MM-DD HH24:MI:SS'
    //     *   NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS'
    //     *
    //     * @var array<string, mixed>
    //     */
    //    public array $default = [
    //        'DSN'        => 'localhost:1521/XEPDB1',
    //        'username'   => 'root',
    //        'password'   => 'root',
    //        'DBDriver'   => 'OCI8',
    //        'DBPrefix'   => '',
    //        'pConnect'   => false,
    //        'DBDebug'    => true,
    //        'charset'    => 'AL32UTF8',
    //        'swapPre'    => '',
    //        'failover'   => [],
    //        'dateFormat' => [
    //            'date'     => 'Y-m-d',
    //            'datetime' => 'Y-m-d H:i:s',
    //            'time'     => 'H:i:s',
    //        ],
    //    ];

    /**
     * This database connection is used when running PHPUnit database tests.
     * Uses an isolated PostgreSQL schema (`ci4_test`) instead of incompatible SQLite3 `:memory:`.
     *
     * @var array<string, mixed>
     */
    public array $tests = [
        'DSN'          => '',
        'hostname'     => '',
        'username'     => '',
        'password'     => '',
        'database'     => '',
        'schema'       => 'ci4_test',
        'DBDriver'     => 'Postgre',
        'DBPrefix'     => '',
        'pConnect'     => false,
        'DBDebug'      => true,
        'charset'      => 'utf8',
        'DBCollat'     => '',
        'swapPre'      => '',
        'encrypt'      => false,
        'compress'     => false,
        'strictOn'     => false,
        'failover'     => [],
        'port'         => 5432,
        'numberNative' => false,
        'foundRows'    => false,
        'sslmode'      => 'require',
        'dateFormat'   => [
            'date'     => 'Y-m-d',
            'datetime' => 'Y-m-d H:i:s',
            'time'     => 'H:i:s',
        ],
    ];

    public function __construct()
    {
        parent::__construct();

        // Ensure that we always set the database group to 'tests' if
        // we are currently running an automated test suite, so that
        // we don't overwrite live data on accident.
        if (ENVIRONMENT === 'testing') {
            $this->defaultGroup = 'tests';
        }

        // Allow a standard DATABASE_URL fallback when database.default.password is unset
        $databaseUrl = env('DATABASE_URL');
        if ($this->default['password'] === '' && is_string($databaseUrl) && $databaseUrl !== '') {
            $parsed = parse_url($databaseUrl);
            if ($parsed !== false) {
                if (! empty($parsed['host'])) {
                    $this->default['hostname'] = $parsed['host'];
                }
                if (! empty($parsed['port'])) {
                    $this->default['port'] = (int) $parsed['port'];
                }
                if (! empty($parsed['user'])) {
                    $this->default['username'] = rawurldecode($parsed['user']);
                }
                if (isset($parsed['pass'])) {
                    $this->default['password'] = rawurldecode($parsed['pass']);
                }
                if (! empty($parsed['path'])) {
                    $dbName = ltrim($parsed['path'], '/');
                    if ($dbName !== '') {
                        $this->default['database'] = $dbName;
                    }
                }
            }
        }

        // Allow common password env var fallbacks if password is still empty
        if ($this->default['password'] === '') {
            $fallbackPassword = env('database_default_password')
                ?? env('database.default.password')
                ?? env('DB_PASSWORD')
                ?? env('PGPASSWORD')
                ?? env('SUPABASE_DB_PASSWORD');
            if (is_string($fallbackPassword) && $fallbackPassword !== '') {
                $this->default['password'] = trim($fallbackPassword, '\'"');
            }
        }

        // Automatically route IPv6-only direct Supabase hosts (db.<ref>.supabase.co)
        // through the IPv4-compatible Supabase Session Pooler
        $currentHost = trim((string) ($this->default['hostname'] ?? ''));
        if (preg_match('/^db\.([a-z0-9]+)\.supabase\.co$/i', $currentHost, $matches)) {
            $projectRef = strtolower($matches[1]);
            $this->default['hostname'] = 'aws-0-ap-southeast-1.pooler.supabase.com';
            $currentUser = trim((string) ($this->default['username'] ?? 'postgres'));
            if ($currentUser === '' || strtolower($currentUser) === 'postgres') {
                $this->default['username'] = 'postgres.' . $projectRef;
            }
        }

        // Inherit PostgreSQL connection settings into the isolated `tests` group when
        // dedicated `database.tests.*` credentials are not explicitly overridden.
        if (ENVIRONMENT === 'testing') {
            $this->tests['DBDriver'] = 'Postgre';
            $this->tests['DBPrefix'] = '';

            if (trim((string) ($this->tests['hostname'] ?? '')) === '') {
                $this->tests['hostname'] = $this->default['hostname'];
                $this->tests['port']     = $this->default['port'];
                $this->tests['database'] = $this->default['database'];
                $this->tests['username'] = $this->default['username'];
                $this->tests['password'] = $this->default['password'];
                $this->tests['sslmode']  = $this->default['sslmode'] ?? 'require';
            } else {
                if (trim((string) ($this->tests['database'] ?? '')) === '') {
                    $this->tests['database'] = $this->default['database'];
                }
                if (trim((string) ($this->tests['username'] ?? '')) === '') {
                    $this->tests['username'] = $this->default['username'];
                }
                if ((string) ($this->tests['password'] ?? '') === '') {
                    $this->tests['password'] = $this->default['password'];
                }
            }

            $testHost = trim((string) ($this->tests['hostname'] ?? ''));
            if (preg_match('/^db\.([a-z0-9]+)\.supabase\.co$/i', $testHost, $tMatches)) {
                $this->tests['hostname'] = 'aws-0-ap-southeast-1.pooler.supabase.com';
                $tUser = trim((string) ($this->tests['username'] ?? 'postgres'));
                if ($tUser === '' || strtolower($tUser) === 'postgres') {
                    $this->tests['username'] = 'postgres.' . strtolower($tMatches[1]);
                }
            }

            $testSchema = strtolower(trim((string) ($this->tests['schema'] ?? 'ci4_test')));
            if ($testSchema === '' || preg_match('/^(ci4_test|test_)[a-z0-9_]{0,50}$/', $testSchema) !== 1) {
                throw new \RuntimeException(
                    'Refusing to run PHPUnit tests against schema "' . $testSchema . '". Configure an isolated PostgreSQL test schema prefixed with "ci4_test" or "test_".'
                );
            }
            $this->tests['schema'] = $testSchema;

            // Mirror the isolated test connection onto `default` as well so even explicit
            // `Database::connect('default')` calls during testing can never touch `public`.
            $this->default = $this->tests;
        }
    }
}
