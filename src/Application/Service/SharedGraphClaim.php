<?php

declare(strict_types=1);

namespace Semitexa\Weave\Application\Service;

use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Query\Operator;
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
 * touches a node taken here. A row whose unique key the account already holds
 * stays shared, so the claim never collides and a second run moves nothing.
 *
 * Runs over the tenant-scoped repositories, so another tenant's rows are never
 * read; the caller wraps it in one transaction.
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
     * @return int rows moved, nodes and edges together
     */
    public function run(array $sources): int
    {
        $taken = $this->takeNodes($sources);

        return count($taken) + $this->takeEdges($sources, $taken);
    }

    /**
     * @param list<string> $sources
     * @return list<string> the ids of the nodes moved
     */
    private function takeNodes(array $sources): array
    {
        /** @var list<Node> $shared */
        $shared = $this->nodes->query()
            ->where(NodeResource::column('owner_id'), Operator::Equals, '')
            ->whereIn(NodeResource::column('source'), $sources)
            ->whereNull(NodeResource::column('ext_ref'))
            ->fetchAllAs(Node::class, $this->mappers);

        $taken = [];
        foreach ($shared as $node) {
            $held = $this->nodes->query()
                ->where(NodeResource::column('owner_id'), Operator::Equals, $this->ownerId)
                ->where(NodeResource::column('kind'), Operator::Equals, $node->getKind()->value)
                ->where(NodeResource::column('title_key'), Operator::Equals, $node->titleKey())
                ->count();
            if ($held > 0) {
                continue;
            }
            $this->nodes->update(new Node(
                id: $node->getId(),
                kind: $node->getKind(),
                title: $node->getTitle(),
                properties: $node->getProperties(),
                source: $node->getSource(),
                createdAt: $node->getCreatedAt(),
                updatedAt: $node->getUpdatedAt(),
                ref: null,
                tenantId: $node->getTenantId(),
                ownerId: $this->ownerId,
            ));
            $taken[] = $node->getId();
        }

        return $taken;
    }

    /**
     * @param list<string> $sources
     * @param list<string> $taken
     */
    private function takeEdges(array $sources, array $taken): int
    {
        $shared = fn () => $this->edges->query()->where(EdgeResource::column('owner_id'), Operator::Equals, '');
        $byId = [];
        /** @var list<Edge> $bySource */
        $bySource = $shared()->whereIn(EdgeResource::column('source'), $sources)->fetchAllAs(Edge::class, $this->mappers);
        foreach ($bySource as $edge) {
            $byId[$edge->getId()] = $edge;
        }
        foreach (array_chunk($taken, 500) as $chunk) {
            foreach (['from_id', 'to_id'] as $end) {
                /** @var list<Edge> $touching */
                $touching = $shared()->whereIn(EdgeResource::column($end), $chunk)->fetchAllAs(Edge::class, $this->mappers);
                foreach ($touching as $edge) {
                    $byId[$edge->getId()] = $edge;
                }
            }
        }

        $moved = 0;
        foreach ($byId as $edge) {
            $held = $this->edges->query()
                ->where(EdgeResource::column('owner_id'), Operator::Equals, $this->ownerId)
                ->where(EdgeResource::column('from_id'), Operator::Equals, $edge->getFromId())
                ->where(EdgeResource::column('to_id'), Operator::Equals, $edge->getToId())
                ->where(EdgeResource::column('relation'), Operator::Equals, $edge->getRelation())
                ->count();
            if ($held > 0) {
                continue;
            }
            $this->edges->update(new Edge(
                id: $edge->getId(),
                fromId: $edge->getFromId(),
                toId: $edge->getToId(),
                relation: $edge->getRelation(),
                weight: $edge->getWeight(),
                source: $edge->getSource(),
                createdAt: $edge->getCreatedAt(),
                updatedAt: $edge->getUpdatedAt(),
                tenantId: $edge->getTenantId(),
                ownerId: $this->ownerId,
            ));
            $moved++;
        }

        return $moved;
    }
}
