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
 * Moves shared rows written before graphs were per account into one account's
 * graph: the work behind {@see GraphStore::claimShared()}.
 *
 * A node is taken when it is shared (owner ''), carries one of the given
 * sources and no ref (a ref is a mirror of a site record, shared by design).
 * An edge is taken when it is shared and either carries one of the sources or
 * touches a node taken here. A shared node whose key the account already holds
 * (it learned the same thing again since) is folded into the account's node:
 * its edges and the properties the account's has not move onto that node and the shared row goes, so nothing personal
 * stays readable by others (Fable, weave#13); a shared edge the account already
 * holds is dropped the same way. A second run finds nothing left.
 *
 * Runs over the tenant-scoped repositories, so another tenant's rows are never
 * read; the caller wraps it in one transaction, and the shared rows are read
 * under a lock, so two accounts claiming at once never split the rows.
 *
 * @internal
 */
final class SharedGraphClaim
{
    public function __construct(
        private readonly DomainRepository $nodes,
        private readonly DomainRepository $edges,
        private readonly MapperRegistry $mappers,
        private readonly string $ownerId,
    ) {
    }

    /**
     * @param list<string> $sources
     * @return list<string> each once
     */
    public static function named(array $sources): array
    {
        if (in_array('', $sources, true)) { // what a write without a source carries, site mirrors among them
            throw new \InvalidArgumentException('Name the sources that wrote personal rows; an empty source names nobody\'s rows and is refused.');
        }

        return array_values(array_unique($sources));
    }

    /**
     * @param list<string> $sources
     * @return int rows moved or folded away, nodes and edges together
     */
    public function run(array $sources): int
    {
        [$taken, $folded] = $this->takeNodes($sources);
        $edges = $this->takeEdges($sources, [...$taken, ...array_keys($folded)], $folded);
        foreach (array_keys($folded) as $id) {
            $this->nodes->deleteWhere(static fn (ResourceModelQuery $q): ResourceModelQuery => $q
                ->where(NodeResource::column('id'), Operator::Equals, $id)
                ->where(NodeResource::column('owner_id'), Operator::Equals, ''));
        }

        return count($taken) + count($folded) + $edges;
    }

    /**
     * @param list<string> $sources
     * @return array{0: list<string>, 1: array<string, string>} the ids of the
     *         nodes moved, and each shared node to fold => the account's node
     *         of the same key
     */
    private function takeNodes(array $sources): array
    {
        /** @var list<Node> $shared */
        $shared = $this->nodes->query()
            ->where(NodeResource::column('owner_id'), Operator::Equals, '')
            ->whereIn(NodeResource::column('source'), $sources)
            ->whereNull(NodeResource::column('ext_ref'))
            ->forUpdate()
            ->fetchAllAs(Node::class, $this->mappers);

        $taken = [];
        $folded = [];
        foreach ($shared as $node) {
            $held = $this->nodes->query()
                ->where(NodeResource::column('owner_id'), Operator::Equals, $this->ownerId)
                ->where(NodeResource::column('kind'), Operator::Equals, $node->getKind()->value)
                ->where(NodeResource::column('title_key'), Operator::Equals, $node->titleKey())
                ->forUpdate() // the fold target cannot be removed under the claim (CodeRabbit, weave#13)
                ->fetchOneAs(Node::class, $this->mappers);
            if ($held instanceof Node) {
                // What only the shared row knew goes with it otherwise; where both say something, the account's own word stands.
                $this->keep($held, array_merge($node->getProperties(), $held->getProperties()));
                $folded[$node->getId()] = $held->getId();
                continue;
            }
            $this->keep($node, $node->getProperties());
            $taken[] = $node->getId();
        }

        return [$taken, $folded];
    }

    /**
     * $node as the account's own, with these properties.
     *
     * @param array<string, mixed> $properties
     */
    private function keep(Node $node, array $properties): void
    {
        $this->nodes->update(new Node(
            id: $node->getId(),
            kind: $node->getKind(),
            title: $node->getTitle(),
            properties: $properties,
            source: $node->getSource(),
            createdAt: $node->getCreatedAt(),
            updatedAt: $node->getUpdatedAt(),
            ref: $node->getRef(),
            tenantId: $node->getTenantId(),
            ownerId: $this->ownerId,
        ));
    }

    /**
     * The shared edges that carry a source or touch a node moved or folded,
     * into the account's graph, and the account's own edges to a folded node;
     * an end on a folded node is re-pointed at the account's node.
     *
     * @param list<string> $sources
     * @param list<string> $touched
     * @param array<string, string> $folded
     */
    private function takeEdges(array $sources, array $touched, array $folded): int
    {
        $shared = fn () => $this->edges->query()->where(EdgeResource::column('owner_id'), Operator::Equals, '')->forUpdate();
        $byId = [];
        /** @var list<Edge> $bySource */
        $bySource = $shared()->whereIn(EdgeResource::column('source'), $sources)->fetchAllAs(Edge::class, $this->mappers);
        foreach ($bySource as $edge) {
            $byId[$edge->getId()] = $edge;
        }
        foreach (array_chunk($touched, 500) as $chunk) {
            foreach (['from_id', 'to_id'] as $end) {
                /** @var list<Edge> $touching */
                $touching = $shared()->whereIn(EdgeResource::column($end), $chunk)->fetchAllAs(Edge::class, $this->mappers);
                foreach ($touching as $edge) {
                    $byId[$edge->getId()] = $edge;
                }
            }
        }

        // The account's own edges to a folded node follow it onto her node
        // (CodeRabbit, weave#13); another account's edges are never touched.
        foreach (array_chunk(array_keys($folded), 500) as $chunk) {
            foreach (['from_id', 'to_id'] as $end) {
                /** @var list<Edge> $own */
                $own = $this->edges->query()
                    ->where(EdgeResource::column('owner_id'), Operator::Equals, $this->ownerId)
                    ->whereIn(EdgeResource::column($end), $chunk)
                    ->forUpdate()
                    ->fetchAllAs(Edge::class, $this->mappers);
                foreach ($own as $edge) {
                    $byId[$edge->getId()] = $edge;
                }
            }
        }

        foreach ($byId as $edge) {
            $this->moveEdge($edge, $folded[$edge->getFromId()] ?? $edge->getFromId(), $folded[$edge->getToId()] ?? $edge->getToId());
        }

        return count($byId);
    }

    /** Into the account's graph with these ends, or gone when the account already holds that edge (or it would loop). */
    private function moveEdge(Edge $edge, string $from, string $to): void
    {
        $held = $this->edges->query()
            ->where(EdgeResource::column('owner_id'), Operator::Equals, $this->ownerId)
            ->where(EdgeResource::column('from_id'), Operator::Equals, $from)
            ->where(EdgeResource::column('to_id'), Operator::Equals, $to)
            ->where(EdgeResource::column('relation'), Operator::Equals, $edge->getRelation())
            ->where(EdgeResource::column('id'), Operator::NotEquals, $edge->getId())
            ->count();
        if ($held > 0 || ($from === $to && $edge->getFromId() !== $edge->getToId())) {
            $this->edges->delete($edge);

            return;
        }
        $this->edges->update(new Edge(
            id: $edge->getId(),
            fromId: $from,
            toId: $to,
            relation: $edge->getRelation(),
            weight: $edge->getWeight(),
            source: $edge->getSource(),
            createdAt: $edge->getCreatedAt(),
            updatedAt: $edge->getUpdatedAt(),
            tenantId: $edge->getTenantId(),
            ownerId: $this->ownerId,
        ));
    }
}
