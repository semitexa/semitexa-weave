<?php

declare(strict_types=1);

namespace Semitexa\Weave\Tests\Integration\Db;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Weave\Application\Console\Command\WeaveDedupCommand;
use Semitexa\Weave\Application\Service\GraphStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Exception\UnknownNodeException;
use Semitexa\Weave\Domain\Model\Edge;
use Semitexa\Weave\Domain\Model\Node;

/**
 * Each account has its own graph beside the site's shared one. A store bound
 * with forOwner() reads its own rows and the shared ones, writes only its own,
 * and finds another account's rows nowhere: not by id, title, ref, search,
 * traversal or count, and never as something to converge onto, rename,
 * remove or merge (tk-os-console-private-per-user).
 */
final class GraphStoreOwnerTest extends TestCase
{
    private OrmManager $orm;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $db = $this->orm->getAdapter();
        $db->execute(
            'CREATE TABLE weave_node (
                id TEXT PRIMARY KEY, tenant_id TEXT, kind TEXT NOT NULL, title TEXT NOT NULL, title_key TEXT NOT NULL,
                token_key TEXT, ext_ref TEXT, properties_json TEXT NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\'
            )',
        );
        $db->execute('CREATE UNIQUE INDEX uniq_weave_node_kind_title ON weave_node (tenant_id, owner_id, kind, title_key)');
        $db->execute('CREATE UNIQUE INDEX uniq_weave_node_ext_ref ON weave_node (tenant_id, owner_id, ext_ref)');
        $db->execute(
            'CREATE TABLE weave_edge (
                id TEXT PRIMARY KEY, tenant_id TEXT, from_id TEXT NOT NULL, to_id TEXT NOT NULL, relation TEXT NOT NULL,
                weight INTEGER NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, owner_id TEXT NOT NULL DEFAULT \'\'
            )',
        );
        $db->execute('CREATE UNIQUE INDEX uniq_weave_edge_triple ON weave_edge (tenant_id, owner_id, from_id, to_id, relation)');
    }

    private function site(): GraphStore
    {
        $store = new GraphStore();
        (new \ReflectionProperty(GraphStore::class, 'orm'))->setValue($store, $this->orm);

        return $store;
    }

    #[Test]
    public function two_accounts_each_hold_their_own_node_of_one_title_and_one_ref(): void
    {
        $anna = $this->site()->forOwner('anna');
        $bohdan = $this->site()->forOwner('bohdan');

        $annaSelf = $anna->upsertNodeByRef(NodeKind::Person, 'os:self', 'Я', ['name' => 'Anna']);
        $bohdanSelf = $bohdan->upsertNodeByRef(NodeKind::Person, 'os:self', 'Я', ['name' => 'Bohdan']);
        $annaTopic = $anna->upsertNode(NodeKind::Topic, 'Semitexa documentation');
        $bohdanTopic = $bohdan->upsertNode(NodeKind::Topic, 'documentation for Semitexa');

        self::assertNotSame($annaSelf->getId(), $bohdanSelf->getId());
        self::assertNotSame($annaTopic->getId(), $bohdanTopic->getId(), 'near-duplicates converge within one graph only');
        self::assertSame(['anna', 'bohdan'], [$annaSelf->getOwnerId(), $bohdanSelf->getOwnerId()]);
        self::assertSame(['name' => 'Anna'], $anna->nodeByRef('os:self')?->getProperties());
        self::assertSame(['name' => 'Bohdan'], $bohdan->nodeByRef('os:self')?->getProperties());
        self::assertNull($this->site()->nodeByRef('os:self'), 'the shared graph holds no one\'s self');
    }

    #[Test]
    public function an_account_reads_its_own_and_the_shared_graph_and_nothing_of_another(): void
    {
        $shared = $this->site()->upsertNodeByRef(NodeKind::Page, 'cms:page:1', 'Home');
        $anna = $this->site()->forOwner('anna');
        $bohdan = $this->site()->forOwner('bohdan');
        $annaNote = $anna->upsertNode(NodeKind::Topic, 'Anna private plan');
        $anna->addEdge($annaNote->getId(), $shared->getId(), 'about');
        $bohdanNote = $bohdan->upsertNode(NodeKind::Topic, 'Bohdan private plan');

        self::assertSame(['Anna private plan'], self::titles($anna->search('private')));
        self::assertSame(['Bohdan private plan'], self::titles($bohdan->search('private')));
        self::assertNull($anna->node($bohdanNote->getId()));
        self::assertSame('Home', $anna->node($shared->getId())?->getTitle());
        self::assertSame('Home', $anna->nodeByRef('cms:page:1')?->getTitle(), 'a shared mirror is found by its ref');
        self::assertSame(['nodes' => 2, 'edges' => 1], $anna->counts());
        self::assertSame(['nodes' => 2, 'edges' => 0], $bohdan->counts());
        self::assertSame(['nodes' => 1, 'edges' => 0], $this->site()->counts(), 'the site sees only the shared graph');
        self::assertEqualsCanonicalizing(['Anna private plan', 'Home'], self::titles($anna->graph()['nodes']));
        self::assertEqualsCanonicalizing(['Bohdan private plan', 'Home'], self::sortedTitles($bohdan->graph()['nodes']));

        // Anna's edge to the shared page is hers: Bohdan's view of the page has no edge.
        self::assertSame([], $bohdan->neighborhood($shared->getId())['edges']);
        self::assertSame(['Anna private plan'], self::titles($anna->neighborhood($shared->getId())['neighbors']));
        self::assertSame([], $bohdan->neighborhood($annaNote->getId())['edges']);
        self::assertNull($bohdan->neighborhood($annaNote->getId())['node']);
        self::assertSame(['nodes' => [], 'edges' => []], $bohdan->subgraph($annaNote->getId()));
    }

    #[Test]
    public function an_account_never_converges_onto_a_shared_or_foreign_node(): void
    {
        $shared = $this->site()->upsertNode(NodeKind::Project, 'Semitexa', ['site' => true]);
        $bohdan = $this->site()->forOwner('bohdan')->upsertNode(NodeKind::Project, 'Semitexa', ['bohdan' => true]);
        $anna = $this->site()->forOwner('anna')->upsertNode(NodeKind::Project, 'Semitexa', ['anna' => true]);

        self::assertSame(3, count(array_unique([$shared->getId(), $bohdan->getId(), $anna->getId()])));
        self::assertSame(['site' => true], $this->site()->node($shared->getId())?->getProperties(), 'the shared node took nothing in');
        self::assertSame(['bohdan' => true], $this->site()->forOwner('bohdan')->node($bohdan->getId())?->getProperties());
    }

    #[Test]
    public function an_account_cannot_rename_remove_or_merge_what_is_not_its_own(): void
    {
        $shared = $this->site()->upsertNode(NodeKind::Topic, 'Site map');
        $bohdan = $this->site()->forOwner('bohdan');
        $foreign = $bohdan->upsertNode(NodeKind::Topic, 'Bohdan only');
        $foreignEdge = $bohdan->addEdge($foreign->getId(), $shared->getId(), 'about');
        $anna = $this->site()->forOwner('anna');
        $own = $anna->upsertNode(NodeKind::Topic, 'Anna only');

        self::assertNull($anna->updateNode($shared->getId(), 'Renamed'), 'shared is read-only to an account');
        self::assertNull($anna->updateNode($foreign->getId(), 'Renamed'));
        $anna->removeNode($shared->getId());
        $anna->removeNode($foreign->getId());
        $anna->removeEdge($foreignEdge->getId());
        $anna->mergeNodes($own->getId(), $shared->getId());
        $anna->mergeNodes($own->getId(), $foreign->getId());
        $anna->mergeNodes($foreign->getId(), $own->getId());

        self::assertSame('Site map', $this->site()->node($shared->getId())?->getTitle());
        self::assertSame('Bohdan only', $bohdan->node($foreign->getId())?->getTitle());
        self::assertSame('Anna only', $anna->node($own->getId())?->getTitle());
        self::assertSame([$foreignEdge->getId()], array_map(static fn (Edge $e): string => $e->getId(), $bohdan->neighborhood($foreign->getId())['edges']));

        try {
            $anna->addEdge($own->getId(), $foreign->getId(), 'knows');
            self::fail('an edge to another account\'s node is refused');
        } catch (UnknownNodeException) {
        }
    }

    #[Test]
    public function an_account_changes_its_own_and_ownership_survives_every_write(): void
    {
        $anna = $this->site()->forOwner('anna');
        $a = $anna->upsertNode(NodeKind::Topic, 'Alpha');
        $b = $anna->upsertNode(NodeKind::Topic, 'Alpha draft');
        $c = $anna->upsertNode(NodeKind::Topic, 'Gamma');
        $anna->addEdge($b->getId(), $c->getId(), 'relates_to');

        self::assertSame('Alpha renamed', $anna->updateNode($a->getId(), 'Alpha renamed')?->getTitle());
        $anna->upsertNode(NodeKind::Topic, 'Alpha renamed', ['more' => 1]);
        $anna->mergeNodes($a->getId(), $b->getId());

        $hood = $anna->neighborhood($a->getId());
        self::assertSame(['anna'], array_values(array_unique(array_map(static fn (Edge $e): string => $e->getOwnerId(), $hood['edges']))));
        self::assertSame(['Gamma'], self::titles($hood['neighbors']));
        self::assertSame('anna', $anna->node($a->getId())?->getOwnerId());
        self::assertSame(['nodes' => 0, 'edges' => 0], $this->site()->counts(), 'nothing of Anna\'s leaked into the shared graph');

        $anna->removeNode($c->getId());
        self::assertSame(['nodes' => 1, 'edges' => 0], $anna->counts());
    }

    /** An edge is deleted before it is written anew on the node that stays: a failure between the two lost it. */
    #[Test]
    public function two_nodes_are_joined_whole_or_not_at_all(): void
    {
        $graph = $this->site();
        $keep = $graph->upsertNode(NodeKind::Topic, 'Alpha');
        $drop = $graph->upsertNode(NodeKind::Topic, 'Omega', ['colour' => 'red']);
        $other = $graph->upsertNode(NodeKind::Topic, 'Gamma');
        $edge = $graph->addEdge($drop->getId(), $other->getId(), 'relates_to');
        $refusals = ['BEFORE INSERT ON weave_edge', 'BEFORE UPDATE ON weave_node', 'BEFORE DELETE ON weave_node'];
        foreach ($refusals as $when) {
            $this->orm->getAdapter()->execute("CREATE TRIGGER refuses {$when} BEGIN SELECT RAISE(ABORT, 'the database is away'); END");
            try {
                $graph->mergeNodes($keep->getId(), $drop->getId());
                self::fail("nothing was refused {$when}");
            } catch (\Throwable $e) {
                self::assertStringContainsString('the database is away', $e->getMessage() . $e->getPrevious()?->getMessage());
            }
            $this->orm->getAdapter()->execute('DROP TRIGGER refuses');

            self::assertSame([$edge->getId()], array_map(static fn (Edge $e): string => $e->getId(), $graph->neighborhood($drop->getId())['edges']), $when);
            self::assertSame([], $graph->neighborhood($keep->getId())['edges'], $when);
            self::assertSame([], $graph->node($keep->getId())?->getProperties(), $when);
        }

        $graph->mergeNodes($keep->getId(), $drop->getId());

        self::assertSame(['Gamma'], self::titles($graph->neighborhood($keep->getId())['neighbors']));
        self::assertNull($graph->node($drop->getId()));
    }

    /**
     * A node that moves from the shared graph to one account (the OS hands its
     * pre-owner nodes over) keeps the edges others drew to it out of their sight.
     */
    #[Test]
    public function an_edge_is_read_only_with_both_ends_readable(): void
    {
        $page = $this->site()->upsertNode(NodeKind::Topic, 'Page');
        $later = $this->site()->upsertNode(NodeKind::Topic, 'Later private');
        $this->site()->addEdge($page->getId(), $later->getId(), 'links');
        $this->orm->getAdapter()->execute("UPDATE weave_node SET owner_id = 'anna' WHERE id = '" . $later->getId() . "'");

        $bohdan = $this->site()->forOwner('bohdan');
        self::assertSame([], $bohdan->neighborhood($page->getId())['edges']);
        self::assertSame([], $bohdan->graph()['edges']);
        self::assertCount(1, $this->site()->forOwner('anna')->graph()['edges']);
        // Counted the way it is read (CodeRabbit, weave#12).
        self::assertSame(0, $bohdan->counts()['edges']);
        self::assertSame(0, $this->site()->counts()['edges']);
        self::assertSame(1, $this->site()->forOwner('anna')->counts()['edges']);
    }

    /** CodeRabbit, weave#12: the shared graph's newer rows used up the limit before the owner filter ran. */
    #[Test]
    public function own_nodes_are_the_owner_s_only_limited_after_the_filter(): void
    {
        $anna = $this->site()->forOwner('anna');
        $anna->upsertNode(NodeKind::Topic, 'Anna old');
        $anna->upsertNode(NodeKind::Topic, 'Anna older');
        $this->orm->getAdapter()->execute("UPDATE weave_node SET updated_at = '2000-01-01 00:00:00'");
        for ($i = 1; $i <= 3; $i++) {
            $this->site()->upsertNode(NodeKind::Topic, 'Shared ' . $i);
        }

        $titles = array_map(static fn (Node $n): string => $n->getTitle(), $anna->ownNodes(2));
        sort($titles);
        self::assertSame(['Anna old', 'Anna older'], $titles);
        self::assertCount(3, $this->site()->ownNodes());
        self::assertSame([], $anna->ownNodes(0), 'a limit of 0 gives none, it is not raised to one');
    }

    #[Test]
    public function dedup_refuses_an_empty_owner_and_a_merge_outside_the_graph(): void
    {
        $one = $this->site()->upsertNode(NodeKind::Topic, 'Docs');
        $two = $this->site()->upsertNode(NodeKind::Project, 'Docs');
        $command = new WeaveDedupCommand();
        (new \ReflectionProperty(WeaveDedupCommand::class, 'graph'))->setValue($command, $this->site());

        foreach (['', '   ', 'Anna'] as $owner) {
            $tester = new CommandTester($command);
            self::assertSame(Command::INVALID, $tester->execute(['--owner' => $owner, '--apply' => true]), var_export($owner, true));
        }
        $tester = new CommandTester($command);
        self::assertSame(Command::FAILURE, $tester->execute(['--owner' => 'anna', '--merge' => $one->getId() . ':' . $two->getId()]));
        self::assertStringContainsString('is not a node of this graph (--owner=anna)', $tester->getDisplay());

        self::assertNotNull($this->site()->node($two->getId()), 'nothing was merged');
        $tester = new CommandTester($command);
        self::assertSame(Command::SUCCESS, $tester->execute(['--merge' => $one->getId() . ':' . $two->getId()]));
        self::assertNull($this->site()->node($two->getId()));
    }

    #[Test]
    public function the_site_merging_shared_nodes_keeps_each_accounts_edge_its_own(): void
    {
        $keep = $this->site()->upsertNode(NodeKind::Topic, 'Docs');
        $drop = $this->site()->upsertNode(NodeKind::Project, 'Docs');
        $anna = $this->site()->forOwner('anna');
        $note = $anna->upsertNode(NodeKind::Topic, 'Anna note');
        $anna->addEdge($note->getId(), $drop->getId(), 'about');

        $this->site()->mergeNodes($keep->getId(), $drop->getId());

        $edges = $anna->neighborhood($keep->getId())['edges'];
        self::assertSame([[$note->getId(), $keep->getId(), 'anna']], array_map(static fn (Edge $e): array => [$e->getFromId(), $e->getToId(), $e->getOwnerId()], $edges));
        self::assertSame(['nodes' => 1, 'edges' => 0], $this->site()->counts());
    }

    /**
     * MySQL compares the owner column case- and accent-insensitively, ignoring
     * some characters: '' = "\x01", "Alice" = "alice". Only an id that cannot
     * collide that way names a graph; SQLite compares bytes, so the guard is
     * what this pins.
     */
    /**
     * What the OS wrote before graphs were per account is handed to one
     * account: the personal rows by source, never a site mirror (a ref) or
     * another source; edges with them; nothing twice
     * (tk-os-console-private-per-user).
     */
    #[Test]
    public function an_account_claims_the_shared_rows_of_its_sources_and_nothing_else(): void
    {
        $self = $this->site()->upsertNode(NodeKind::Person, 'You', [], 'os:self');
        $fact = $this->site()->upsertNode(NodeKind::Topic, 'Tax report', [], 'os:assistant');
        $page = $this->site()->upsertNodeByRef(NodeKind::Topic, 'cms:page:1', 'Pricing', [], 'os:assistant');
        $map = $this->site()->upsertNode(NodeKind::Topic, 'Home', [], 'cms:map');
        $this->site()->addEdge($self->getId(), $fact->getId(), 'knows', 100, 'os:assistant');
        $this->site()->addEdge($self->getId(), $map->getId(), 'works_on', 100, 'cms:map');
        $this->site()->addEdge($page->getId(), $map->getId(), 'links', 100, 'cms:map');
        $this->site()->addEdge($map->getId(), $page->getId(), 'mentions', 100, 'os:weaver');

        $anna = $this->site()->forOwner('anna');
        self::assertSame(5, $anna->claimShared(['os:self', 'os:assistant', 'os:weaver']), 'two nodes, three edges');

        self::assertSame(['Tax report', 'You'], self::sortedTitles($anna->ownNodes()));
        self::assertSame(['Home', 'Pricing'], self::sortedTitles($this->site()->ownNodes()), 'a ref mirror and another source stay shared');
        $bohdan = $this->site()->forOwner('bohdan');
        self::assertNull($bohdan->node($fact->getId()));
        self::assertSame(['Home', 'Pricing'], self::titles($bohdan->graph()['nodes']));
        self::assertSame(['links'], array_map(static fn (Edge $e): string => $e->getRelation(), $bohdan->graph()['edges']));
        self::assertCount(4, $anna->graph()['edges']);

        self::assertSame(0, $anna->claimShared(['os:self', 'os:assistant', 'os:weaver']), 'a second claim moves nothing');
        self::assertSame(0, $bohdan->claimShared(['os:self', 'os:assistant', 'os:weaver']), 'nor does another account\'s');
    }

    /**
     * A shared node the account has since learned again is folded into the
     * account's own: left shared it would stay readable by everyone (Fable,
     * weave#13). Its edges and what only it knew move onto the account's node,
     * an edge between two folded nodes too, and one the account already holds
     * is dropped.
     */
    #[Test]
    public function a_shared_row_the_account_already_holds_is_folded_into_its_own(): void
    {
        $anna = $this->site()->forOwner('anna');
        $own = $anna->upsertNode(NodeKind::Topic, 'Tax report', ['mine' => true], 'os:assistant');
        $ownYou = $anna->upsertNode(NodeKind::Person, 'You', [], 'os:self');
        $anna->addEdge($ownYou->getId(), $own->getId(), 'knows', 100, 'os:assistant');
        $shared = $this->site()->upsertNode(NodeKind::Topic, 'Tax report', ['mine' => false, 'old' => true], 'os:assistant');
        $sharedYou = $this->site()->upsertNode(NodeKind::Person, 'You', [], 'os:self');
        $page = $this->site()->upsertNodeByRef(NodeKind::Topic, 'cms:page:1', 'Pricing', [], 'cms:map');
        $this->site()->addEdge($sharedYou->getId(), $shared->getId(), 'knows', 100, 'os:assistant');
        $this->site()->addEdge($sharedYou->getId(), $shared->getId(), 'asked_about', 100, 'os:weaver');
        $this->site()->addEdge($shared->getId(), $page->getId(), 'mentions', 100, 'os:weaver');
        // Her own link to the shared copy follows it onto her node (CodeRabbit, weave#13).
        $note = $anna->upsertNode(NodeKind::Note, 'Call the accountant', [], 'os:assistant');
        $anna->addEdge($note->getId(), $shared->getId(), 'about', 100, 'os:assistant');

        self::assertSame(6, $anna->claimShared(['os:self', 'os:assistant', 'os:weaver']), 'two nodes folded, three shared edges, her own link');

        self::assertNull($this->site()->node($shared->getId()));
        self::assertNull($this->site()->node($sharedYou->getId()));
        self::assertSame(['Pricing'], self::sortedTitles($this->site()->forOwner('bohdan')->graph()['nodes']));
        self::assertEquals(['mine' => true, 'old' => true], $anna->node($own->getId())?->getProperties(), 'what only the old one knew, and her word where both speak');
        $edges = array_map(
            static fn (Edge $e): string => $e->getFromId() . ' ' . $e->getRelation() . ' ' . $e->getToId(),
            $anna->graph()['edges'],
        );
        sort($edges);
        $expected = [
            $ownYou->getId() . ' asked_about ' . $own->getId(),
            $ownYou->getId() . ' knows ' . $own->getId(),
            $own->getId() . ' mentions ' . $page->getId(),
            $note->getId() . ' about ' . $own->getId(),
        ];
        sort($expected);
        self::assertSame($expected, $edges, 'onto her nodes, the edge she held once');
        self::assertSame(0, $anna->claimShared(['os:self', 'os:assistant', 'os:weaver']));
    }

    /** What people told the assistant before graphs were per account is nobody else's to read until somebody claims it. */
    #[Test]
    public function an_account_can_leave_out_what_nobody_has_claimed_yet(): void
    {
        $sources = ['os:self', 'os:assistant'];
        $self = $this->site()->upsertNode(NodeKind::Person, 'You', [], 'os:self');
        $fact = $this->site()->upsertNode(NodeKind::Topic, 'Tax report', [], 'os:assistant');
        $page = $this->site()->upsertNodeByRef(NodeKind::Topic, 'cms:page:1', 'Tax pricing', [], 'os:assistant');
        $map = $this->site()->upsertNode(NodeKind::Topic, 'Tax home', [], 'cms:map');
        $this->site()->addEdge($self->getId(), $fact->getId(), 'knows', 100, 'os:assistant');
        $this->site()->addEdge($fact->getId(), $map->getId(), 'about', 100, 'cms:map');
        $this->site()->addEdge($map->getId(), $page->getId(), 'told', 100, 'os:assistant');
        $this->site()->addEdge($page->getId(), $map->getId(), 'links', 100, 'cms:map');

        $bohdan = $this->site()->withoutShared($sources)->forOwner('bohdan');
        $note = $bohdan->upsertNode(NodeKind::Note, 'Tax call', [], 'os:assistant');
        $link = $bohdan->addEdge($note->getId(), $map->getId(), 'about', 100, 'os:assistant');
        $names = ['Tax call', 'Tax home', 'Tax pricing'];

        self::assertSame($names, self::sortedTitles($bohdan->graph()['nodes']), 'his own of the same source, and the site\'s mirrors');
        self::assertSame($names, self::sortedTitles($bohdan->search('tax')));
        self::assertEqualsCanonicalizing(['about', 'links'], array_map(static fn (Edge $e): string => $e->getRelation(), $bohdan->graph()['edges']));
        self::assertSame(['nodes' => 3, 'edges' => 2], $bohdan->counts());
        self::assertSame([null, null], [$bohdan->node($self->getId()), $bohdan->node($fact->getId())]);
        self::assertSame(['Tax home', 'Tax pricing'], self::sortedTitles($this->site()->withoutShared($sources)->ownNodes()), 'the unbound store too');
        try {
            $bohdan->addEdge($note->getId(), $fact->getId(), 'about');
            self::fail('a node that is left out is no end of an edge');
        } catch (UnknownNodeException) {
        }
        self::assertEqualsCanonicalizing([$link->getId()], array_map(
            static fn (Edge $e): string => $e->getId(),
            array_filter($bohdan->subgraph($map->getId(), 2)['edges'], static fn (Edge $e): bool => $e->getRelation() === 'about'),
        ));
        self::assertSame(4, $this->site()->forOwner('bohdan')->withoutShared([])->counts()['nodes'] - 1, 'nothing named, nothing left out');

        $anna = $this->site()->withoutShared($sources)->forOwner('anna');
        self::assertSame(5, $anna->claimShared($sources), 'hers to claim all the same');
        self::assertSame(['Tax home', 'Tax pricing', 'Tax report', 'You'], self::sortedTitles($anna->graph()['nodes']));
        self::assertSame($names, self::sortedTitles($bohdan->graph()['nodes']));

        $this->expectException(\InvalidArgumentException::class);
        $this->site()->withoutShared(['']);
    }

    #[Test]
    public function a_claim_needs_a_bound_store_and_named_sources(): void
    {
        $this->site()->upsertNode(NodeKind::Topic, 'Tax report', [], 'os:assistant');
        self::assertSame(0, $this->site()->forOwner('anna')->claimShared([]));
        try {
            $this->site()->forOwner('anna')->claimShared(['os:assistant', '']);
            self::fail('an empty source names nobody\'s rows: refused, not claimed');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame('', $this->site()->ownNodes()[0]->getOwnerId(), 'nothing moved by the refused call');

        $this->expectException(\LogicException::class);
        $this->site()->claimShared(['os:assistant']);
    }

    #[Test]
    public function only_an_id_that_cannot_collide_under_the_collation_names_a_graph(): void
    {
        foreach (['', '  ', "\x01", "\u{200B}", 'Alice', 'u1 ', "u1\x01", 'é', str_repeat('a', 65), 'a/b'] as $id) {
            try {
                $this->site()->forOwner($id);
                self::fail('accepted ' . json_encode($id));
            } catch (\InvalidArgumentException) {
            }
        }
        foreach (['0193f1c2-7a4e-7b1d-9c3e-2f6a8b9d0e1f', 'os-desktop', 'u1', 'a.b:c_d', str_repeat('a', 64)] as $id) {
            self::assertSame($id, $this->site()->forOwner($id)->ownerId());
        }
    }

    /**
     * @param list<Node> $nodes
     * @return list<string>
     */
    private static function titles(array $nodes): array
    {
        return array_map(static fn (Node $n): string => $n->getTitle(), $nodes);
    }

    /**
     * @param list<Node> $nodes
     * @return list<string>
     */
    private static function sortedTitles(array $nodes): array
    {
        $titles = self::titles($nodes);
        sort($titles);

        return $titles;
    }
}
