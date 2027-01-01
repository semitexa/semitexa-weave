<?php

declare(strict_types=1);

namespace Semitexa\Weave\Domain\Contract;

use Semitexa\Weave\Domain\Model\Node;

/**
 * A graph store that keeps each account's graph apart within a tenant.
 *
 * A store as injected is unbound: it is the site's shared graph (owner ''),
 * the one a site map or another record mirror writes. {@see forOwner()} binds a
 * copy to one account. A bound store:
 *
 * - reads that account's nodes and edges and the shared graph, and an edge
 *   only when both its ends are among them;
 * - writes only the account's own rows: a new node or edge is the account's,
 *   and a node it would converge onto (same title, same content words, same
 *   ref) must be the account's own, never a shared or a foreign one;
 * - treats the shared graph as read-only: updateNode() answers null for a
 *   shared node exactly as for a missing one, removeNode()/removeEdge() leave
 *   it, mergeNodes() refuses one that is not the account's own.
 *
 * Another account's rows are never read, so for every call they are missing.
 * Kept apart from {@see GraphStoreInterface} so the stores and doubles that
 * implement only that one keep working.
 */
interface OwnedGraphStoreInterface extends GraphStoreInterface
{
    /**
     * A copy of this store bound to one account's graph.
     *
     * @throws \InvalidArgumentException unless the id is lowercase letters,
     *         digits and "_.:-", up to 64 characters (a uuid's text form is):
     *         the shared graph is the unbound store, never an account named '',
     *         and the owner column compares case- and accent-insensitively
     */
    public function forOwner(string $ownerId): self;

    /**
     * A copy of this store that leaves out the shared rows {@see claimShared()}
     * would take for these sources: nodes with one of them and no ref, edges
     * with one of them, and every edge on such a node. They are what one person
     * told an assistant before graphs were per account, and until somebody
     * claims them nobody else is to read them. Writes go to the same rows as
     * before, but addEdge() knows no node that is left out.
     *
     * @param list<string> $sources
     * @throws \InvalidArgumentException on an empty source, as claimShared()
     */
    public function withoutShared(array $sources): self;

    /** The account this store is bound to; '' when it is the shared graph. */
    public function ownerId(): string;

    /**
     * The bound owner's own nodes only, newest first, at most $limit: what a
     * clean-up of one graph works on (the shared graph's when unbound).
     * A limit of 0 gives none; a negative one is refused.
     *
     * @throws \InvalidArgumentException on a negative $limit
     * @return list<Node>
     */
    public function ownNodes(int $limit = 500): array;

    /**
     * Moves the shared rows these sources wrote before graphs were per
     * account into the bound account's graph: nodes with one of the sources
     * and no ref (a ref mirrors a site record and stays shared), and shared
     * edges that carry one of the sources or touch a node moved. A shared
     * node whose key the account already holds is folded into the account's
     * node (its edges re-pointed, the properties the account's has not added,
     * the shared row removed) and a shared edge
     * the account already holds is removed, so nothing personal stays shared
     * and a second call moves nothing. One transaction, the shared rows read
     * under a lock, the ambient tenant only.
     *
     * @param list<string> $sources
     * @throws \LogicException on the unbound store
     * @throws \InvalidArgumentException on an empty source: '' is what a write
     *         without a source carries, so it names nobody's personal rows
     * @return int rows moved or folded away, nodes and edges together
     */
    public function claimShared(array $sources): int;
}
