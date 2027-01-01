<?php

declare(strict_types=1);

namespace Semitexa\Weave\Application\Service;

use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Weave\Application\Db\MySQL\Model\EdgeResource;
use Semitexa\Weave\Application\Db\MySQL\Model\NodeResource;
use Semitexa\Weave\Domain\Model\Edge;
use Semitexa\Weave\Domain\Model\Node;

/**
 * The owner-aware row access behind {@see GraphStore}: which nodes and edges a
 * store bound to $ownerId reads (its own and the shared graph's, '') and which
 * it changes (its own only). Built per call over the tenant-scoped
 * repositories, so the tenant filter still applies to every query. Of the
 * shared graph it can leave out the rows of some sources ($leftOut), those
 * {@see SharedGraphClaim} would take.
 *
 * @internal
 */
final class GraphRows
{
    /** @param list<string> $leftOut */
    public function __construct(
        private readonly DomainRepository $nodes,
        private readonly DomainRepository $edges,
        private readonly MapperRegistry $mappers,
        private readonly string $ownerId,
        private readonly string $tenantId,
        private readonly array $leftOut = [],
    ) {
    }

    /**
     * Edges this store reads whose ends it reads too, counted in the
     * database: an edge of the shared graph may point at a person's node,
     * and to anyone else it is not there (CodeRabbit, weave#12).
     */
    public function readableEdgeCount(): int
    {
        $query = $this->visibleEdges();
        if ($this->ownerId === '') {
            $query->whereRaw(
                'from_id IN (SELECT n.id FROM weave_node n WHERE n.tenant_id = ? AND n.owner_id = ?)'
                . ' AND to_id IN (SELECT n.id FROM weave_node n WHERE n.tenant_id = ? AND n.owner_id = ?)',
                [$this->tenantId, '', $this->tenantId, ''],
            );
        } else {
            $query->whereRaw(
                'from_id IN (SELECT n.id FROM weave_node n WHERE n.tenant_id = ? AND n.owner_id IN (?, ?))'
                . ' AND to_id IN (SELECT n.id FROM weave_node n WHERE n.tenant_id = ? AND n.owner_id IN (?, ?))',
                [$this->tenantId, $this->ownerId, '', $this->tenantId, $this->ownerId, ''],
            );
        }
        foreach ($this->leftOut as $source) {
            $query->whereRaw(
                'from_id NOT IN (SELECT n.id FROM weave_node n WHERE n.tenant_id = ? AND n.owner_id = ? AND n.ext_ref IS NULL AND n.source = ?)'
                . ' AND to_id NOT IN (SELECT n.id FROM weave_node n WHERE n.tenant_id = ? AND n.owner_id = ? AND n.ext_ref IS NULL AND n.source = ?)',
                [$this->tenantId, '', $source, $this->tenantId, '', $source],
            );
        }

        return $query->count();
    }

    public function visibleNodes(): ResourceModelQuery
    {
        $query = $this->nodes->query()->whereIn(NodeResource::column('owner_id'), $this->readableOwners());
        foreach ($this->leftOut as $source) {
            $query->whereRaw('NOT (owner_id = ? AND ext_ref IS NULL AND source = ?)', ['', $source]);
        }

        return $query;
    }

    public function ownNodes(): ResourceModelQuery
    {
        return $this->nodes->query()->where(NodeResource::column('owner_id'), Operator::Equals, $this->ownerId);
    }

    /** An edge on a node that is left out is among them: {@see withReadableEnds()} and {@see readableEdgeCount()} drop it. */
    public function visibleEdges(): ResourceModelQuery
    {
        $query = $this->edges->query()->whereIn(EdgeResource::column('owner_id'), $this->readableOwners());
        foreach ($this->leftOut as $source) {
            $query->whereRaw('NOT (owner_id = ? AND source = ?)', ['', $source]);
        }

        return $query;
    }

    /** One node this store reads (its own or the shared graph's), by id. */
    public function visibleNode(string $id): ?Node
    {
        return $this->oneNode($this->visibleNodes()->where(NodeResource::column('id'), Operator::Equals, $id));
    }

    /** One of this store's own nodes, by id: the only kind it changes. */
    public function ownNode(string $id): ?Node
    {
        return $this->oneNode($this->ownNodes()->where(NodeResource::column('id'), Operator::Equals, $id));
    }

    /** Whether the tenant holds this node, whoever's it is (the far end of an edge being moved). */
    public function nodeExists(string $id): bool
    {
        return $this->nodes->query()->where(NodeResource::column('id'), Operator::Equals, $id)->count() > 0;
    }

    /** The node of $ownerId's graph mirroring this record, or null. */
    public function nodeByRefOf(string $ref, string $ownerId): ?Node
    {
        if ($ref === '') {
            return null;
        }

        return $this->oneNode($this->nodes->query()
            ->where(NodeResource::column('owner_id'), Operator::Equals, $ownerId)
            ->where(NodeResource::column('ext_ref'), Operator::Equals, $ref));
    }

    /**
     * Batched node hydration for a set of ids — one `WHERE id IN(...)` instead
     * of one SELECT per id. Nodes this store reads only; keyed by id.
     *
     * @param list<string> $ids
     * @return array<string, Node>
     */
    public function visibleNodesByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        /** @var list<Node> $nodes */
        $nodes = $this->visibleNodes()
            ->whereIn(NodeResource::column('id'), $ids)
            ->fetchAllAs(Node::class, $this->mappers);

        $map = [];
        foreach ($nodes as $node) {
            $map[$node->getId()] = $node;
        }

        return $map;
    }

    /** One of this store's own edges, by id. */
    public function ownEdge(string $id): ?Edge
    {
        $edge = $this->edges->query()
            ->where(EdgeResource::column('owner_id'), Operator::Equals, $this->ownerId)
            ->where(EdgeResource::column('id'), Operator::Equals, $id)
            ->fetchOneAs(Edge::class, $this->mappers);

        return $edge instanceof Edge ? $edge : null;
    }

    /**
     * Every edge this store reads with an endpoint in $ids, deduped by edge id —
     * two batched `WHERE from_id IN(...)` / `WHERE to_id IN(...)` queries (the
     * query builder has no OR-group, so a union of two INs replaces it) instead
     * of a pair of SELECTs per node.
     *
     * @param list<string> $ids
     * @return list<Edge>
     */
    public function visibleEdgesTouching(array $ids): array
    {
        return $this->edgesTouching($ids, fn (): ResourceModelQuery => $this->visibleEdges());
    }

    /**
     * Every edge with an endpoint in $ids, whoever drew it: what goes with a
     * node that is removed or merged away.
     *
     * @param list<string> $ids
     * @return list<Edge>
     */
    public function allEdgesTouching(array $ids): array
    {
        return $this->edgesTouching($ids, fn (): ResourceModelQuery => $this->edges->query());
    }

    /**
     * The edges whose both ends this store reads. $known holds nodes already
     * read; the other ends are looked up in batches.
     *
     * @param list<Edge> $edges
     * @param list<Node> $known
     * @return list<Edge>
     */
    public function withReadableEnds(array $edges, array $known): array
    {
        $readable = [];
        foreach ($known as $node) {
            $readable[$node->getId()] = true;
        }
        $unknown = [];
        foreach ($edges as $edge) {
            foreach ([$edge->getFromId(), $edge->getToId()] as $end) {
                if (!isset($readable[$end])) {
                    $unknown[$end] = true;
                }
            }
        }
        foreach (array_chunk(array_keys($unknown), 500) as $chunk) {
            foreach ($this->visibleNodesByIds($chunk) as $id => $_node) {
                $readable[$id] = true;
            }
        }

        return array_values(array_filter(
            $edges,
            static fn (Edge $edge): bool => isset($readable[$edge->getFromId()], $readable[$edge->getToId()]),
        ));
    }

    /**
     * The edges with both ends among these nodes, without another look at the database.
     *
     * @param list<Edge> $edges
     * @param array<string, Node> $nodes by id
     * @return list<Edge>
     */
    public static function among(array $edges, array $nodes): array
    {
        return array_values(array_filter(
            $edges,
            static fn (Edge $edge): bool => isset($nodes[$edge->getFromId()], $nodes[$edge->getToId()]),
        ));
    }

    /**
     * @param list<string> $ids
     * @param \Closure(): ResourceModelQuery $query
     * @return list<Edge>
     */
    private function edgesTouching(array $ids, \Closure $query): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        /** @var list<Edge> $from */
        $from = $query()
            ->whereIn(EdgeResource::column('from_id'), $ids)
            ->fetchAllAs(Edge::class, $this->mappers);
        /** @var list<Edge> $to */
        $to = $query()
            ->whereIn(EdgeResource::column('to_id'), $ids)
            ->fetchAllAs(Edge::class, $this->mappers);

        $byId = [];
        foreach (array_merge($from, $to) as $edge) {
            $byId[$edge->getId()] = $edge;
        }

        return array_values($byId);
    }

    private function oneNode(ResourceModelQuery $query): ?Node
    {
        $node = $query->fetchOneAs(Node::class, $this->mappers);

        return $node instanceof Node ? $node : null;
    }

    /**
     * The owners whose rows this store reads: its own and the shared graph's.
     *
     * @return list<string>
     */
    private function readableOwners(): array
    {
        return $this->ownerId === '' ? [''] : [$this->ownerId, ''];
    }
}
