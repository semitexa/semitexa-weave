<?php

declare(strict_types=1);

namespace Semitexa\Weave\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;
use Semitexa\Orm\Metadata\HasColumnReferences;
use Semitexa\Orm\Metadata\HasRelationReferences;

/**
 * ORM resource for a directed, typed Weave edge. Deduped per tenant by
 * (tenant_id, from_id, to_id, relation) via the unique index; from_id/to_id are
 * indexed for neighbourhood queries. `weight` is a 0–100 confidence.
 *
 * tenant_id leads the unique index: without it one tenant's triple blocked the
 * same triple in every other tenant, which told a caller that the edge existed
 * and let it stop another tenant's write. An install created before that moves
 * over with `orm:sync` (the index is dropped and re-added under the same
 * name; no row can conflict, the wider key only relaxes it). `owner_id` joins
 * it the same way: each account's edges are its own.
 */
#[FromTable(name: 'weave_edge')]
#[Index(columns: ['tenant_id', 'owner_id', 'from_id', 'to_id', 'relation'], unique: true, name: 'uniq_weave_edge_triple')]
#[Index(columns: ['from_id'], name: 'idx_weave_edge_from')]
#[Index(columns: ['to_id'], name: 'idx_weave_edge_to')]
#[TenantScoped(strategy: 'same_storage', column: 'tenant_id')]
final readonly class EdgeResource
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        /** Owning tenant; edges are tenant-local (from_id/to_id are tenant node ids). */
        #[Column(type: MySqlType::Varchar, length: 64, nullable: true)]
        public ?string $tenant_id,

        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $from_id,

        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $to_id,

        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $relation,

        #[Column(type: MySqlType::Int)]
        public int $weight,

        #[Column(type: MySqlType::Varchar, length: 128)]
        public string $source,

        #[Column(type: MySqlType::Datetime)]
        public \DateTimeImmutable $created_at,

        #[Column(type: MySqlType::Datetime)]
        public \DateTimeImmutable $updated_at,
        /**
         * The account whose graph this row belongs to; '' is the site's shared
         * graph, which every account reads and only an unbound store writes.
         */
        #[Column(type: MySqlType::Varchar, length: 64, default: '')]
        public string $owner_id = '',
    ) {
    }
}
