<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use PDO;

/**
 * Temporary login roles on the disposable test server, used to build connections whose
 * current_user and session_user differ. Every statement runs through the verified,
 * re-verified administrative connection; role names and passwords are generated here, and
 * cleanup only drops roles this helper created (terminating their sessions first).
 */
final class ScratchRoles
{
    private const PREFIX = 'guard_role_';

    /** @var list<string> */
    private array $created = [];

    public function __construct(private readonly TestDatabase $admin, private readonly TestDatabaseConfig $config)
    {
    }

    /**
     * Creates a non-superuser login role and returns a configuration that connects as it.
     *
     * @param bool $memberOfTestUser when true the role may SET ROLE to the test user
     */
    public function create(bool $memberOfTestUser = false): TestDatabaseConfig
    {
        $name = self::PREFIX . bin2hex(random_bytes(5));
        $password = bin2hex(random_bytes(12));
        $this->admin->administer(sprintf("CREATE ROLE %s LOGIN PASSWORD '%s'", $this->quote($name), $password));
        $this->created[] = $name;
        if ($memberOfTestUser) {
            $this->admin->administer(sprintf('GRANT %s TO %s', $this->quote($this->config->user), $this->quote($name)));
        }

        return new TestDatabaseConfig($this->config->host, $this->config->port, $this->config->name, $name, $password);
    }

    /** A plain connection (not guard-verified) as the given configuration's user. */
    public function connect(TestDatabaseConfig $config): PDO
    {
        return (new ConnectionFactory())->connect(
            DatabaseSettings::fromEnvironment([
                'DB_HOST' => $config->host, 'DB_PORT' => $config->port, 'DB_NAME' => $config->name,
                'DB_USER' => $config->user, 'DB_PASSWORD' => $config->password,
            ]),
            5,
            30000
        );
    }

    /**
     * @return array{current: string, session: string}
     */
    public static function identities(PDO $pdo): array
    {
        $row = $pdo->query('SELECT current_user AS current_user_name, session_user AS session_user_name')->fetch(PDO::FETCH_ASSOC);

        return ['current' => (string) $row['current_user_name'], 'session' => (string) $row['session_user_name']];
    }

    /**
     * Terminates the roles' sessions and drops them. A role stays listed until its DROP succeeded.
     *
     * @throws TestDatabaseRefused when the administrative connection no longer verifies
     */
    public function dropAll(): void
    {
        foreach ($this->created as $index => $name) {
            if (!str_starts_with($name, self::PREFIX)) {
                throw new TestDatabaseRefused('Refusing to drop a role that is not a scratch role.');
            }
            $this->admin->administer(sprintf(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = '%s'",
                $name
            ));
            $this->admin->administer('DROP ROLE IF EXISTS ' . $this->quote($name));
            unset($this->created[$index]);
        }
        $this->created = array_values($this->created);
    }

    /** @return list<string> */
    public function names(): array
    {
        return $this->created;
    }

    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
