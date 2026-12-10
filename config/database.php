<?php
declare(strict_types=1);

final class ApplicationPDO extends PDO
{
    private bool $simulationMode = false;
    private int $simulationDepth = 0;

    public function enableSimulationMode(): void
    {
        if ($this->simulationMode) {
            return;
        }

        if (parent::inTransaction()) {
            throw new RuntimeException('لا يمكن بدء وضع المحاكاة أثناء معاملة مفتوحة.');
        }

        parent::beginTransaction();
        $this->simulationMode = true;
        register_shutdown_function(function (): void {
            $this->rollbackSimulation();
        });
    }

    public function simulationModeEnabled(): bool
    {
        return $this->simulationMode;
    }

    public function beginTransaction(): bool
    {
        if (!$this->simulationMode) {
            return parent::beginTransaction();
        }

        $this->simulationDepth++;
        $this->exec('SAVEPOINT developer_simulation_' . $this->simulationDepth);
        return true;
    }

    public function commit(): bool
    {
        if (!$this->simulationMode) {
            return parent::commit();
        }

        if ($this->simulationDepth > 0) {
            $this->exec('RELEASE SAVEPOINT developer_simulation_' . $this->simulationDepth);
            $this->simulationDepth--;
        }
        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->simulationMode) {
            return parent::rollBack();
        }

        if ($this->simulationDepth > 0) {
            $savepoint = 'developer_simulation_' . $this->simulationDepth;
            $this->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $this->exec('RELEASE SAVEPOINT ' . $savepoint);
            $this->simulationDepth--;
        }
        return true;
    }

    public function rollbackSimulation(): void
    {
        if (!$this->simulationMode) {
            return;
        }

        if (parent::inTransaction()) {
            parent::rollBack();
        }
        $this->simulationDepth = 0;
        $this->simulationMode = false;
    }
}

final class Database
{
    private static ?PDO $connection = null;

    public static function connect(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $localConfigPath = __DIR__ . '/database.local.php';
        $localConfig = is_file($localConfigPath) ? require $localConfigPath : [];
        if (!is_array($localConfig)) {
            throw new RuntimeException('Invalid UAT database configuration.');
        }
        $host = (string) ($localConfig['host'] ?? '');
        $port = filter_var($localConfig['port'] ?? 3306, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $name = (string) ($localConfig['name'] ?? '');
        $user = (string) ($localConfig['user'] ?? '');
        $pass = (string) ($localConfig['pass'] ?? '');

        // Require explicitly dedicated names; never use the Live DB_* environment.
        foreach ([$name, $user] as $identifier) {
            if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $identifier)
                || !preg_match('/(?:^|_)uat(?:_|$)/i', $identifier)) {
                throw new RuntimeException('UAT requires a dedicated database and user with uat in their names.');
            }
        }
        if (!preg_match('/\A[a-zA-Z0-9.:-]+\z/', $host) || $port === false || trim($pass) === '') {
            throw new RuntimeException('Incomplete UAT database configuration.');
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $mysqlInitCommand = defined('Pdo\Mysql::ATTR_INIT_COMMAND')
            ? constant('Pdo\Mysql::ATTR_INIT_COMMAND')
            : (defined('PDO::MYSQL_ATTR_INIT_COMMAND') ? constant('PDO::MYSQL_ATTR_INIT_COMMAND') : null);
        if ($mysqlInitCommand !== null) {
            $options[$mysqlInitCommand] = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci";
        }

        self::$connection = new ApplicationPDO($dsn, $user, $pass, $options);
        // Baghdad uses UTC+03:00 year-round. Setting it per connection keeps
        // NOW(), CURRENT_TIMESTAMP and PHP-rendered document times identical.
        self::$connection->exec("SET time_zone = '+03:00'");

        return self::$connection;
    }
}
