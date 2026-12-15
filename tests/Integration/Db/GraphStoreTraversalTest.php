<?php

declare(strict_types=1);

namespace Semitexa\Weave\Tests\Integration\Db;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Weave\Application\Service\GraphStore;
use Semitexa\Weave\Domain\Enum\NodeKind;

/**
 * neighborhood() and subgraph() used to issue one SELECT per neighbour/visited
 * node (edgesFrom + edgesTo + node), an O(N) round-trip cliff on the request
 * hot path (Workspace focus render / recall skill). They now batch node and
 * edge loads (WHERE id IN / from_id IN / to_id IN), so the query count is a
 * small constant independent of the node's degree.
 *
 * Both the result shape (behaviour parity) and the bounded, N-independent query
 * count are asserted against a real in-memory SQLite graph.
 */
final class GraphStoreTraversalTest extends TestCase
{
    private OrmManager $orm;
    private CountingAdapter $counter;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $real = $this->orm->getAdapter();
        $real->execute(
            'CREATE TABLE weave_node (
                id TEXT PRIMARY KEY, tenant_id TEXT, kind TEXT NOT NULL, title TEXT NOT NULL, title_key TEXT NOT NULL,
                token_key TEXT, ext_ref TEXT, properties_json TEXT NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\'
            )',
        );
        $real->execute('CREATE UNIQUE INDEX uniq_weave_node_kind_title ON weave_node (tenant_id, owner_id, kind, title_key)');
        $real->execute('CREATE UNIQUE INDEX uniq_weave_node_ext_ref ON weave_node (tenant_id, owner_id, ext_ref)');
        $real->execute(
            'CREATE TABLE weave_edge (
                id TEXT PRIMARY KEY, tenant_id TEXT, from_id TEXT NOT NULL, to_id TEXT NOT NULL, relation TEXT NOT NULL,
                weight INTEGER NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\'
            )',
        );
        $real->execute('CREATE UNIQUE INDEX uniq_weave_edge_triple ON weave_edge (tenant_id, owner_id, from_id, to_id, relation)');

        // Count queries only from here on — the counter wraps the real adapter.
        $this->counter = new CountingAdapter($real);
        (new \ReflectionProperty(OrmManager::class, 'adapter'))->setValue($this->orm, $this->counter);
    }

    #[Test]
    public function neighborhood_returns_the_centre_its_edges_and_existing_neighbours(): void
    {
        $store = $this->store();
        $c = $store->upsertNode(NodeKind::Topic, 'Centre')->getId();
        $n1 = $store->upsertNode(NodeKind::Topic, 'N1')->getId();
        $n2 = $store->upsertNode(NodeKind::Topic, 'N2')->getId();
        $store->addEdge($c, $n1, 'relates_to');
        $store->addEdge($n2, $c, 'relates_to'); // incoming edge — neighbour via to→from
        // Orphan: target node absent. Written as a row, since addEdge() refuses
        // an end that is not a node; such rows are what a removed node left.
        $this->counter->execute(
            "INSERT INTO weave_edge (id, tenant_id, from_id, to_id, relation, weight, source, created_at, updated_at)
             VALUES ('orphan-edge', 'default', '" . $c . "', 'ghost-missing', 'relates_to', 100, '', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
        );

        $this->counter->reset();
        $hood = $store->neighborhood($c);
        $queries = $this->counter->count;

        self::assertSame('Centre', $hood['node']?->getTitle());
        // An edge comes back only with both ends readable: the orphan's far end is no node.
        self::assertSame(
            [[$c, $n1], [$n2, $c]],
            array_map(static fn ($e): array => [$e->getFromId(), $e->getToId()], $hood['edges']),
        );
        $neighborTitles = array_map(static fn($n) => $n->getTitle(), $hood['neighbors']);
        sort($neighborTitles);
        self::assertSame(['N1', 'N2'], $neighborTitles, 'existing neighbours only — the ghost is dropped');

        self::assertLessThanOrEqual(3, $queries, 'neighborhood must be a small constant number of queries');
    }

    #[Test]
    public function subgraph_walks_to_depth_and_includes_internal_cross_links(): void
    {
        $store = $this->store();
        $c = $store->upsertNode(NodeKind::Topic, 'C')->getId();
        $a = $store->upsertNode(NodeKind::Topic, 'A')->getId();
        $b = $store->upsertNode(NodeKind::Topic, 'B')->getId();
        $far = $store->upsertNode(NodeKind::Topic, 'Far')->getId(); // 2 hops from C, via A
        $store->addEdge($c, $a, 'relates_to');
        $store->addEdge($c, $b, 'relates_to');
        $store->addEdge($a, $b, 'relates_to'); // cross-link between two depth-1 nodes
        $store->addEdge($a, $far, 'relates_to');

        $depth1 = $store->subgraph($c, 1);
        $titles1 = array_map(static fn($n) => $n->getTitle(), $depth1['nodes']);
        sort($titles1);
        self::assertSame(['A', 'B', 'C'], $titles1, 'depth 1 = centre + direct neighbours');
        // Internal edges among {C,A,B}: C-A, C-B, and the A-B cross-link.
        self::assertCount(3, $depth1['edges'], 'includes the A–B cross-link, excludes A→Far (Far not in set)');

        $depth2 = $store->subgraph($c, 2);
        $titles2 = array_map(static fn($n) => $n->getTitle(), $depth2['nodes']);
        sort($titles2);
        self::assertSame(['A', 'B', 'C', 'Far'], $titles2, 'depth 2 pulls in Far');
        self::assertCount(4, $depth2['edges'], 'now A→Far is internal too');
    }

    #[Test]
    public function subgraph_query_count_does_not_grow_with_the_node_degree(): void
    {
        $store = $this->store();
        $hub = $store->upsertNode(NodeKind::Topic, 'Hub')->getId();
        for ($i = 0; $i < 5; $i++) {
            $store->addEdge($hub, $store->upsertNode(NodeKind::Topic, "leaf-$i")->getId(), 'relates_to');
        }
        $this->counter->reset();
        $store->subgraph($hub, 1);
        $withFive = $this->counter->count;

        $hub2 = $store->upsertNode(NodeKind::Topic, 'Hub2')->getId();
        for ($i = 0; $i < 20; $i++) {
            $store->addEdge($hub2, $store->upsertNode(NodeKind::Topic, "leaf2-$i")->getId(), 'relates_to');
        }
        $this->counter->reset();
        $store->subgraph($hub2, 1);
        $withTwenty = $this->counter->count;

        self::assertSame($withFive, $withTwenty, 'batched traversal is O(hops), not O(degree)');
        self::assertLessThanOrEqual(6, $withTwenty, 'depth-1 subgraph is a handful of queries regardless of degree');
    }

    private function store(): GraphStore
    {
        $store = new GraphStore();
        (new \ReflectionProperty(GraphStore::class, 'orm'))->setValue($store, $this->orm);

        return $store;
    }
}

/**
 * Counts execute()/query() round-trips. Extends SqliteAdapter (sharing the
 * inner's PDO) so the transactional write path — which detects SQLite via
 * `instanceof SqliteAdapter` and runs on getPdo() — still works; graph-setup
 * writes go direct to the shared PDO (uncounted), while the traversal READS
 * this test asserts on flow through execute()/query() and ARE counted.
 */
final class CountingAdapter extends SqliteAdapter
{
    public int $count = 0;

    public function __construct(private readonly SqliteAdapter $inner)
    {
        parent::__construct('sqlite::memory:'); // never opened — getPdo() is overridden
    }

    public function reset(): void
    {
        $this->count = 0;
    }

    public function getPdo(): \PDO
    {
        return $this->inner->getPdo();
    }

    public function execute(string $sql, array $params = []): QueryResult
    {
        $this->count++;
        return $this->inner->execute($sql, $params);
    }

    public function query(string $sql): QueryResult
    {
        $this->count++;
        return $this->inner->query($sql);
    }

    public function supports(ServerCapability $capability): bool
    {
        return $this->inner->supports($capability);
    }

    public function getServerVersion(): string
    {
        return $this->inner->getServerVersion();
    }

    public function lastInsertId(): string
    {
        return $this->inner->lastInsertId();
    }
}
