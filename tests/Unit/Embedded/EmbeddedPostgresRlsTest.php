<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Embedded;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Optional PostgreSQL row-security check. Skips when the local CI image has
 * no reachable PostgreSQL with the flow_test database.
 */
final class EmbeddedPostgresRlsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql_flow');
        $app['config']->set('database.connections.pgsql_flow', [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '5432',
            'database' => 'flow_test',
            'username' => 'flow_app',
            'password' => 'flow_app',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }

    public function test_row_security_hides_rows_without_matching_set_local(): void
    {
        try {
            DB::connection('pgsql_flow')->getPdo();
        } catch (PDOException $e) {
            $this->markTestSkipped('PostgreSQL flow_test is not available: '.$e->getMessage());
        }

        $admin = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=flow_test', 'flow', 'flow');
        $admin->exec('DROP TABLE IF EXISTS host_rls_probe');
        $admin->exec('CREATE TABLE host_rls_probe (id text primary key, org_id text not null, note text not null)');
        $admin->exec('GRANT ALL ON TABLE host_rls_probe TO flow_app');
        $admin->exec('ALTER TABLE host_rls_probe OWNER TO flow_app');

        $pdo = DB::connection('pgsql_flow')->getPdo();
        $pdo->exec('ALTER TABLE host_rls_probe ENABLE ROW LEVEL SECURITY');
        $pdo->exec('ALTER TABLE host_rls_probe FORCE ROW LEVEL SECURITY');
        $pdo->exec("CREATE POLICY host_rls_probe_org ON host_rls_probe USING (org_id = current_setting('app.org_id', true))");

        $pdo->beginTransaction();
        $pdo->exec("SET LOCAL app.org_id = 'org-a'");
        $pdo->exec("INSERT INTO host_rls_probe (id, org_id, note) VALUES ('1', 'org-a', 'visible')");
        $pdo->commit();

        $pdo->beginTransaction();
        $none = $pdo->query('SELECT count(*) FROM host_rls_probe')->fetchColumn();
        $pdo->rollBack();

        $pdo->beginTransaction();
        $pdo->exec("SET LOCAL app.org_id = 'org-b'");
        $other = $pdo->query('SELECT count(*) FROM host_rls_probe')->fetchColumn();
        $pdo->rollBack();

        $pdo->beginTransaction();
        $pdo->exec("SET LOCAL app.org_id = 'org-a'");
        $own = $pdo->query('SELECT count(*) FROM host_rls_probe')->fetchColumn();
        $pdo->rollBack();

        $this->assertSame(0, (int) $none);
        $this->assertSame(0, (int) $other);
        $this->assertSame(1, (int) $own);

        $pdo->exec('DROP TABLE IF EXISTS host_rls_probe');
    }
}
