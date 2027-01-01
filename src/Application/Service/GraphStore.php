<?php

declare(strict_types=1);

namespace Semitexa\Weave\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Orm\Application\Service\OrmBackedStore;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Weave\Application\Db\MySQL\Model\EdgeResource;
use Semitexa\Weave\Application\Db\MySQL\Model\NodeResource;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Contract\OwnedGraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Exception\EdgeNotStoredException;
use Semitexa\Weave\Domain\Exception\UnknownNodeException;
use Semitexa\Weave\Domain\Model\Edge;
use Semitexa\Weave\Domain\Model\Node;
use Semitexa\Weave\Domain\Model\Relation;
use Semitexa\Weave\Domain\Model\TitleKey;

/**
 * The Weave graph store — idempotent upsert of typed nodes/edges over the ORM
 * (tables `weave_node` / `weave_edge`). Nodes dedup by (kind, normalised title);
 * edges by (from, to, relation), so the same entity/relationship woven twice
 * doesn't duplicate. The store speaks {@see Node}/{@see Edge} throughout; the
 * row shape — the JSON property bag, the string kind, the derived `title_key` —
 * lives behind {@see \Semitexa\Weave\Application\Db\MySQL\Mapper\NodeMapper}.
 *
 * OrmManager wiring (injection + lazy fallback + memoized repositories) comes
 * from {@see OrmBackedStore}.
 *
 * As injected it is the site's shared graph; {@see forOwner()} binds a copy to
 * one account's graph, read beside the shared one and written alone (the
 * contract is on {@see OwnedGraphStoreInterface}).
 */
#[SatisfiesServiceContract(of: GraphStoreInterface::class)]
#[SatisfiesServiceContract(of: OwnedGraphStoreInterface::class)]
class GraphStore implements OwnedGraphStoreInterface
{
    use OrmBackedStore;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    /**
     * Ambient-tenant seam (coroutine-local), resolved AT CALL TIME. The graph
     * is per-tenant knowledge: nodes()/edges() bind this so every read is
     * filtered and every write is stamped. Mirrors CalendarEventDbRepository.
     */
    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /** The account this store is bound to; '' is the site's shared graph. */
    private string $ownerId = '';

    /** @var list<string> sources whose shared rows this store does not read ({@see withoutShared()}) */
    private array $leftOut = [];

    /**
     * The shape an account id must have to name a graph. The owner column
     * compares under the table's case- and accent-insensitive collation, where
     * '' equals "\x01" and "Alice" equals "alice": a looser id could match the
     * shared graph or another account's rows (Fable, tk-os-console-private-per-user).
     * Lowercase, as a uuid's text form is, and never folded here.
     */
    private const OWNER_ID = '/^[a-z0-9][a-z0-9_.:-]{0,63}$/D';

    public function forOwner(string $ownerId): static
    {
        if (preg_match(self::OWNER_ID, $ownerId) !== 1) {
            throw new \InvalidArgumentException('A graph is bound to an account by an id of lowercase letters, digits and "_.:-", up to 64 characters; the shared graph is the unbound store.');
        }
        $bound = clone $this;
        $bound->ownerId = $ownerId;

        return $bound;
    }

    public function withoutShared(array $sources): static
    {
        $copy = clone $this;
        $copy->leftOut = SharedGraphClaim::named($sources);

        return $copy;
    }

    public function ownerId(): string
    {
        return $this->ownerId;
    }

    /** Test seam — production path uses property injection. */
    public function withTenantContextStore(TenantContextStoreInterface $store): self
    {
        $this->tenantContextStore = $store;

        return $this;
    }

    public function upsertNode(NodeKind $kind, string $title, array $properties = [], string $source = ''): Node
    {
        $title = trim($title);
        $titleKey = TitleKey::exact($title);
        $now = new \DateTimeImmutable();

        $existing = $this->existingNodeByKey($kind, $titleKey);
        if ($existing instanceof Node) {
            return $this->mergeIntoNode($existing, $title !== '' ? $title : $existing->getTitle(), $properties, $source, $now);
        }

        // Near-duplicate guard: phrasings with one sorted content-token set ("Semitexa
        // documentation" == "documentation for Semitexa") converge onto the existing
        // node; its (earlier) title stays canonical, new properties merge in.
        $nearDup = $this->findNearDuplicateNode($kind, $title);
        if ($nearDup instanceof Node) {
            return $this->mergeIntoNode($nearDup, $nearDup->getTitle(), $properties, $source, $now);
        }

        $node = new Node(
            id: Uuid7::generate(),
            kind: $kind,
            title: $title,
            properties: $properties,
            source: $source,
            createdAt: $now,
            updatedAt: $now,
            tenantId: $this->currentTenantId(),
            ownerId: $this->ownerId,
        );

        try {
            $this->nodes()->insert($node);

            return $node;
        } catch (\Throwable $e) {
            // Lost the first-write race: a concurrent upsertNode of the same
            // (kind, title_key) inserted first, and the unique index
            // uniq_weave_node_kind_title rejected ours (both coroutines passed
            // the exact-match and near-dup scans before either inserted). The
            // winner's row exists now — converge onto it and merge our
            // properties in, rather than propagating a spurious failure and
            // losing this upsert. If no row is present it was a real error, not
            // the race: rethrow.
            $winner = $this->existingNodeByKey($kind, $titleKey);
            if ($winner instanceof Node) {
                return $this->mergeIntoNode($winner, $title !== '' ? $title : $winner->getTitle(), $properties, $source, $now);
            }

            throw $e;
        }
    }

    /** Exact-match lookup by (kind, normalised title) among this store's own nodes. Also the post-collision re-read. */
    protected function existingNodeByKey(NodeKind $kind, string $titleKey): ?Node
    {
        $node = $this->rows()->ownNodes()
            ->where(NodeResource::column('kind'), Operator::Equals, $kind->value)
            ->where(NodeResource::column('title_key'), Operator::Equals, $titleKey)
            ->fetchOneAs(Node::class, $this->mapperRegistry());

        return $node instanceof Node ? $node : null;
    }

    /**
     * Same content-token set among this store's own nodes, via idx_weave_node_kind_token (was: scan 500 nodes, ~10 ms, blind past them), compared
     * in PHP (a _ci collation also returns accent variants). Pre-token_key rows (NULL) next; ref mirrors never.
     */
    protected function findNearDuplicateNode(NodeKind $kind, string $title): ?Node
    {
        $tokenKey = TitleKey::tokenSet($title);
        $sameKind = fn () => $this->rows()->ownNodes()->where(NodeResource::column('kind'), Operator::Equals, $kind->value)->whereNull(NodeResource::column('ext_ref'));
        /** @param list<Node> $candidates */
        $match = static fn (array $candidates): ?Node => array_values(array_filter($candidates, static fn (Node $c): bool => $c->tokenKey() === $tokenKey))[0] ?? null;

        return $match($sameKind()->where(NodeResource::column('token_key'), Operator::Equals, $tokenKey)->fetchAllAs(Node::class, $this->mapperRegistry()))
            ?? $match($sameKind()->whereNull(NodeResource::column('token_key'))->limit(500)->fetchAllAs(Node::class, $this->mapperRegistry()));
    }

    /**
     * Merge properties/source into an existing node (last-title-wins per the caller's resolution) and persist.
     *
     * @param array<string, mixed> $properties
     */
    private function mergeIntoNode(Node $existing, string $title, array $properties, string $source, \DateTimeImmutable $now): Node
    {
        $merged = new Node(
            id: $existing->getId(),
            kind: $existing->getKind(),
            title: $title,
            properties: array_merge($existing->getProperties(), $properties),
            source: $existing->getSource() !== '' ? $existing->getSource() : $source,
            createdAt: $existing->getCreatedAt(),
            updatedAt: $now,
            ref: $existing->getRef(),
            tenantId: $this->currentTenantId(),
            ownerId: $existing->getOwnerId(),
        );
        $this->nodes()->update($merged);

        return $merged;
    }

    /**
     * Merge $dropId into $keepId: every edge is repointed to the kept node
     * (collisions with an existing (from,to,relation) edge and would-be
     * self-loops are dropped), properties merge (the kept node wins on
     * conflicts), and the duplicate node is removed. The primitive behind
     * near-duplicate cleanup (weave:dedup).
     */
    public function mergeNodes(string $keepId, string $dropId): void
    {
        // Both must be this store's own: a bound store never folds a shared or
        // another account's node into its own, nor its own into one of those.
        $keep = $this->rows()->ownNode($keepId);
        $drop = $this->rows()->ownNode($dropId);
        if ($keepId === $dropId || !$keep instanceof Node || !$drop instanceof Node) {
            return;
        }

        // Whole or not at all: an edge is deleted before it is written anew, and a failure between the two would lose it.
        $this->orm()->getTransactionManager()->run(function () use ($keep, $drop, $keepId, $dropId): void {
            // Every edge on the dropped node moves, whoever's it is (a shared node
            // merged by the site carries edges accounts drew to it); each keeps its owner.
            foreach ($this->rows()->allEdgesTouching([$dropId]) as $edge) {
                $newFrom = $edge->getFromId() === $dropId ? $keepId : $edge->getFromId();
                $newTo = $edge->getToId() === $dropId ? $keepId : $edge->getToId();
                $this->edges()->delete($edge);
                if ($newFrom === $newTo || !$this->rows()->nodeExists($newFrom === $keepId ? $newTo : $newFrom)) {
                    continue; // a self-loop carries no information, nor does an edge whose other end is no node here
                }
                // storeEdge() dedups on (owner, from, to, relation), so collisions collapse.
                $this->storeEdge($newFrom, $newTo, $edge->getRelation(), $edge->getWeight(), $edge->getSource(), $edge->getOwnerId());
            }

            $now = new \DateTimeImmutable();
            $this->nodes()->update(new Node(
                id: $keep->getId(),
                kind: $keep->getKind(),
                title: $keep->getTitle(),
                properties: array_merge($drop->getProperties(), $keep->getProperties()),
                source: $keep->getSource() !== '' ? $keep->getSource() : $drop->getSource(),
                createdAt: $keep->getCreatedAt(),
                updatedAt: $now,
                ref: $keep->getRef(),
                tenantId: $this->currentTenantId(),
                ownerId: $keep->getOwnerId(),
            ));
            $this->nodes()->delete($drop);
        });
    }

    public function addEdge(string $fromId, string $toId, string $relation, int $weight = 100, string $source = ''): Edge
    {
        // Both ends must be nodes this store reads. A foreign node and a missing one get one answer: no oracle.
        UnknownNodeException::unlessKnown($this->rows()->visibleNodesByIds([$fromId, $toId]), $fromId, $toId);

        return $this->storeEdge($fromId, $toId, $relation, $weight, $source, $this->ownerId);
    }

    /** Write an edge of $ownerId's graph, or fold into the one it already has. Both ends are checked by the caller. */
    private function storeEdge(string $fromId, string $toId, string $relation, int $weight, string $source, string $ownerId): Edge
    {
        $relation = Relation::normalise($relation);
        $weight = max(0, min(100, $weight));
        $now = new \DateTimeImmutable();

        $existing = $this->existingEdgeByTriple($fromId, $toId, $relation, $ownerId);
        if ($existing instanceof Edge) {
            return $this->mergeIntoEdge($existing, $fromId, $toId, $relation, $weight, $source, $now);
        }

        $edge = new Edge(
            id: Uuid7::generate(),
            fromId: $fromId,
            toId: $toId,
            relation: $relation,
            weight: $weight,
            source: $source,
            createdAt: $now,
            updatedAt: $now,
            tenantId: $this->currentTenantId(),
            ownerId: $ownerId,
        );

        try {
            $this->edges()->insert($edge);

            return $edge;
        } catch (\Throwable $e) {
            // Lost the first-write race: a concurrent addEdge of the same
            // (from_id, to_id, relation) inserted first and the unique index
            // uniq_weave_edge_triple rejected ours. Converge onto the winner
            // and fold in our weight (max). A duplicate this tenant cannot see
            // (index not yet synced to carry tenant_id) keeps the driver's text for the log.
            $winner = $this->existingEdgeByTriple($fromId, $toId, $relation, $ownerId);
            if ($winner instanceof Edge) {
                return $this->mergeIntoEdge($winner, $fromId, $toId, $relation, $weight, $source, $now);
            }

            throw $e instanceof ConstraintViolationException ? new EdgeNotStoredException($e) : $e;
        }
    }

    /** Exact-match lookup by (owner, from_id, to_id, relation). Also the post-collision re-read. */
    protected function existingEdgeByTriple(string $fromId, string $toId, string $relation, string $ownerId): ?Edge
    {
        $edge = $this->edges()->query()
            ->where(EdgeResource::column('owner_id'), Operator::Equals, $ownerId)
            ->where(EdgeResource::column('from_id'), Operator::Equals, $fromId)
            ->where(EdgeResource::column('to_id'), Operator::Equals, $toId)
            ->where(EdgeResource::column('relation'), Operator::Equals, $relation)
            ->fetchOneAs(Edge::class, $this->mapperRegistry());

        return $edge instanceof Edge ? $edge : null;
    }

    /** Fold a new assertion into an existing edge: weight upgrades (max), source fills if empty, then persist. */
    private function mergeIntoEdge(Edge $existing, string $fromId, string $toId, string $relation, int $weight, string $source, \DateTimeImmutable $now): Edge
    {
        $merged = new Edge(
            id: $existing->getId(),
            fromId: $fromId,
            toId: $toId,
            relation: $relation,
            weight: max($weight, $existing->getWeight()), // an asserted edge upgrades an inferred one
            source: $existing->getSource() !== '' ? $existing->getSource() : $source,
            createdAt: $existing->getCreatedAt(),
            updatedAt: $now,
            tenantId: $this->currentTenantId(),
            ownerId: $existing->getOwnerId(),
        );
        $this->edges()->update($merged);

        return $merged;
    }

    public function updateNode(string $id, ?string $title = null, array $properties = []): ?Node
    {
        // Only this store's own node: a shared one is read-only here, and answers as a missing one does.
        $existing = $this->rows()->ownNode($id);
        if (!$existing instanceof Node) {
            return null;
        }

        $newTitle = ($title !== null && trim($title) !== '') ? trim($title) : $existing->getTitle();
        $updated = new Node(
            id: $existing->getId(),
            kind: $existing->getKind(),
            title: $newTitle,
            properties: array_merge($existing->getProperties(), $properties),
            source: $existing->getSource(),
            createdAt: $existing->getCreatedAt(),
            updatedAt: new \DateTimeImmutable(),
            ref: $existing->getRef(),
            tenantId: $this->currentTenantId(),
            ownerId: $existing->getOwnerId(),
        );
        $this->nodes()->update($updated);

        return $updated;
    }

    public function node(string $id): ?Node
    {
        return $this->rows()->visibleNode($id);
    }

    public function nodesByKind(NodeKind $kind, int $limit = 0): array
    {
        $query = $this->rows()->visibleNodes()
            ->where(NodeResource::column('kind'), Operator::Equals, $kind->value)
            ->orderBy(NodeResource::column('updated_at'), Direction::Desc);
        if ($limit > 0) {
            $query->limit($limit);
        }

        /** @var list<Node> $nodes */
        $nodes = $query->fetchAllAs(Node::class, $this->mapperRegistry());

        return $nodes;
    }

    public function search(string $term, int $limit = 20): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }
        /** @var list<Node> $hits */
        $hits = $this->rows()->visibleNodes()
            ->whereLike(NodeResource::column('title'), '%' . $term . '%')
            ->orderBy(NodeResource::column('updated_at'), Direction::Desc)
            ->limit($limit)
            ->fetchAllAs(Node::class, $this->mapperRegistry());

        return $hits;
    }

    public function neighborhood(string $nodeId): array
    {
        // 2 edge queries + 1 node query, regardless of degree — was O(neighbours)
        // (one node() SELECT per neighbour plus one for the centre).
        $edges = $this->rows()->visibleEdgesTouching([$nodeId]);

        $neighborIds = [];
        foreach ($edges as $edge) {
            $other = $edge->getFromId() === $nodeId ? $edge->getToId() : $edge->getFromId();
            $neighborIds[$other] = true;
        }
        $neighborIds = array_keys($neighborIds);

        $nodeMap = $this->rows()->visibleNodesByIds(array_merge([$nodeId], $neighborIds));
        if (!isset($nodeMap[$nodeId])) {
            return ['node' => null, 'edges' => [], 'neighbors' => []]; // not a node this store reads
        }

        $neighbors = [];
        foreach ($neighborIds as $id) {
            if (isset($nodeMap[$id])) {
                $neighbors[] = $nodeMap[$id];
            }
        }
        // An edge only with both ends readable here: a node another account took keeps its id out of sight.
        $edges = GraphRows::among($edges, $nodeMap);

        return ['node' => $nodeMap[$nodeId], 'edges' => $edges, 'neighbors' => $neighbors];
    }

    public function subgraph(string $nodeId, int $depth = 1): array
    {
        $depth = max(1, min(3, $depth));
        $centerMap = $this->rows()->visibleNodesByIds([$nodeId]);
        if (!isset($centerMap[$nodeId])) {
            return ['nodes' => [], 'edges' => []];
        }

        /** @var array<string, \Semitexa\Weave\Domain\Model\Node> $nodes */
        $nodes = [$nodeId => $centerMap[$nodeId]];
        $frontier = [$nodeId];

        // Batched BFS: 2 edge queries + 1 node query PER HOP (depth ≤ 3), instead
        // of 3 SELECTs per visited node (edgesFrom + edgesTo + node) — O(hops),
        // not O(N). A hub node no longer explodes the query count.
        for ($hop = 0; $hop < $depth && $frontier !== []; $hop++) {
            $candidateIds = [];
            foreach ($this->rows()->visibleEdgesTouching($frontier) as $edge) {
                foreach ([$edge->getFromId(), $edge->getToId()] as $end) {
                    if (!isset($nodes[$end])) {
                        $candidateIds[$end] = true;
                    }
                }
            }
            $candidateIds = array_keys($candidateIds);
            $newNodes = $this->rows()->visibleNodesByIds($candidateIds);

            $next = [];
            foreach ($candidateIds as $id) {
                if (isset($newNodes[$id])) {
                    $nodes[$id] = $newNodes[$id];
                    $next[] = $id;
                }
            }
            $frontier = $next;
        }

        // Every internal edge of the discovered node set, in one batched pass.
        // This subsumes the old per-node BFS edge collection AND the rim
        // cross-link sweep (edges between two included nodes reached via other
        // paths); dangling edges to non-existent nodes are naturally excluded.
        $edges = GraphRows::among($this->rows()->visibleEdgesTouching(array_keys($nodes)), $nodes);

        return ['nodes' => array_values($nodes), 'edges' => $edges];
    }

    /**
     * @param list<NodeKind>|null $kinds
     * @return array{nodes: list<Node>, edges: list<Edge>}
     */
    public function graph(int $limit = 500, ?array $kinds = null): array
    {
        $limit = max(1, $limit);
        $nodeQuery = $this->rows()->visibleNodes();

        if ($kinds !== null) {
            $nodeQuery->whereIn(
                NodeResource::column('kind'),
                array_map(static fn (NodeKind $kind): string => $kind->value, $kinds),
            );
        }

        /** @var list<Node> $nodes */
        $nodes = $nodeQuery
            ->orderBy(NodeResource::column('updated_at'), Direction::Desc)
            ->limit($limit)
            ->fetchAllAs(Node::class, $this->mapperRegistry());
        /** @var list<Edge> $edges */
        $edges = $this->rows()->visibleEdges()
            ->limit($limit * 8)
            ->fetchAllAs(Edge::class, $this->mapperRegistry());

        return ['nodes' => $nodes, 'edges' => $this->rows()->withReadableEnds($edges, $nodes)];
    }

    /**
     * Upsert a node whose identity is a record outside the graph.
     *
     * {@see upsertNode()} identifies by title, which is right for a graph a
     * language model infers from conversation and wrong for one that mirrors
     * records: renaming a page would mint a second node, and the near-duplicate
     * guard could quietly fuse two genuinely different places whose titles
     * happen to share their content words. Here the ref is the identity and the
     * title is just data that can change freely.
     */
    public function upsertNodeByRef(
        NodeKind $kind,
        string $ref,
        string $title,
        array $properties = [],
        string $source = '',
    ): Node {
        $ref = trim($ref);
        if ($ref === '') {
            throw new \InvalidArgumentException('A referenced node needs a non-empty ref.');
        }

        $title = trim($title);
        $now = new \DateTimeImmutable();
        $existing = $this->rows()->nodeByRefOf($ref, $this->ownerId);

        if ($existing instanceof Node) {
            $updated = new Node(
                id: $existing->getId(),
                kind: $kind,
                title: $title !== '' ? $title : $existing->getTitle(),
                properties: array_merge($existing->getProperties(), $properties),
                source: $source !== '' ? $source : $existing->getSource(),
                createdAt: $existing->getCreatedAt(),
                updatedAt: $now,
                ref: $ref,
                tenantId: $this->currentTenantId(),
                ownerId: $existing->getOwnerId(),
            );
            $this->nodes()->update($updated);

            return $updated;
        }

        $node = new Node(
            id: Uuid7::generate(),
            kind: $kind,
            title: $title,
            properties: $properties,
            source: $source,
            createdAt: $now,
            updatedAt: $now,
            ref: $ref,
            tenantId: $this->currentTenantId(),
            ownerId: $this->ownerId,
        );
        $this->nodes()->insert($node);

        return $node;
    }

    /** The node mirroring this record, or null: this store's own first, then the shared graph's. */
    public function nodeByRef(string $ref): ?Node
    {
        $ref = trim($ref);

        return $this->rows()->nodeByRefOf($ref, $this->ownerId) ?? ($this->ownerId !== '' ? $this->rows()->nodeByRefOf($ref, '') : null);
    }

    public function removeNode(string $id): void
    {
        // The node locked before its edges are read: a claim folding edges onto it finishes first (CodeRabbit, weave#13).
        $this->orm()->getTransactionManager()->run(function () use ($id): void {
            $node = $this->rows()->ownNodes()->where(NodeResource::column('id'), Operator::Equals, $id)->forUpdate()->fetchOneAs(Node::class, $this->mapperRegistry());
            if (!$node instanceof Node) {
                return; // a shared or missing node is not this store's to remove
            }
            // The node is gone for everyone, so is every edge on it, whoever drew it.
            foreach ($this->rows()->allEdgesTouching([$id]) as $edge) {
                $this->edges()->delete($edge);
            }
            $this->nodes()->delete($node);
        });
    }

    public function removeEdge(string $id): void
    {
        $edge = $this->rows()->ownEdge($id);
        if ($edge instanceof Edge) {
            $this->edges()->delete($edge);
        }
    }

    public function claimShared(array $sources): int
    {
        if ($this->ownerId === '') {
            throw new \LogicException('claimShared() moves shared rows into an account\'s graph: bind the store with forOwner() first.');
        }
        $sources = SharedGraphClaim::named($sources);
        if ($sources === []) {
            return 0;
        }
        $claim = new SharedGraphClaim($this->nodes(), $this->edges(), $this->mapperRegistry(), $this->ownerId);

        return (int) $this->orm()->getTransactionManager()->run(static fn (): int => $claim->run($sources));
    }

    public function ownNodes(int $limit = 500): array
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException(sprintf('ownNodes() takes a limit of 0 or more, %d given.', $limit));
        }
        if ($limit === 0) {
            return []; // at most none: a zero limit is not raised to one (CodeRabbit, weave#12)
        }

        /** @var list<Node> */
        return $this->rows()->visibleNodes()
            ->where(NodeResource::column('owner_id'), Operator::Equals, $this->ownerId)
            ->orderBy(NodeResource::column('updated_at'), Direction::Desc)
            ->limit($limit)
            ->fetchAllAs(Node::class, $this->mapperRegistry());
    }

    public function counts(): array
    {
        return [
            'nodes' => $this->rows()->visibleNodes()->count(),
            'edges' => $this->rows()->readableEdgeCount(),
        ];
    }

    /** This store's owner-aware row access, over the tenant's repositories. */
    private function rows(): GraphRows
    {
        return new GraphRows($this->nodes(), $this->edges(), $this->mapperRegistry(), $this->ownerId, $this->currentTenantId(), $this->leftOut);
    }

    private function nodes(): DomainRepository
    {
        return $this->domainRepository(NodeResource::class, Node::class)->forTenant($this->currentTenantId());
    }

    private function edges(): DomainRepository
    {
        return $this->domainRepository(EdgeResource::class, Edge::class)->forTenant($this->currentTenantId());
    }

    /**
     * Current tenant id, or the 'default' sentinel — never null, so the
     * fail-closed tenant filter always binds a concrete value.
     */
    private function currentTenantId(): string
    {
        return TenantContextAccess::tenantIdOrDefault($this->tenantContextStore()->tryGet());
    }

    /**
     * The ambient tenant store, injected or built.
     *
     * The store keeps the context in a coroutine-local, so an instance built
     * here reads exactly what an injected one would. Returning null when the
     * property is unset — which is what this did — silently answered 'default'
     * for every caller that constructs the store bare, and under a tenant
     * fan-out that is one tenant's graph handed to the next.
     */
    private function tenantContextStore(): TenantContextStoreInterface
    {
        return $this->tenantContextStore ??= new DefaultTenantContextStore();
    }
}
