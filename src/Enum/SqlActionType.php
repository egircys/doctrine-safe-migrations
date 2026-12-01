<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Enum;

/**
 * Normalized SQL statement or ALTER TABLE clause action kind.
 *
 * @api
 */
enum SqlActionType: string
{
    case AddColumn = 'add_column';
    case DropColumn = 'drop_column';
    case RenameTable = 'rename_table';
    case RenameColumn = 'rename_column';
    case AlterColumnType = 'alter_column_type';
    case AlterColumnSetNotNull = 'alter_column_set_not_null';
    case AddConstraint = 'add_constraint';
    case DropConstraint = 'drop_constraint';
    case AddIndex = 'add_index';
    case ModifyColumn = 'modify_column';
    case ChangeColumn = 'change_column';
    case ValidateConstraint = 'validate_constraint';
    case TableOption = 'table_option';
    case CreateTable = 'create_table';
    case DropTable = 'drop_table';
    case CreateIndex = 'create_index';
    case DropIndex = 'drop_index';
    case Reindex = 'reindex';
    case Vacuum = 'vacuum';
    case VacuumFull = 'vacuum_full';
    case Cluster = 'cluster';
    case RefreshMaterializedView = 'refresh_materialized_view';
    case AttachPartition = 'attach_partition';
    case DetachPartition = 'detach_partition';
    case DropPartition = 'drop_partition';
    case TruncatePartition = 'truncate_partition';
    case TableRebuildOption = 'table_rebuild_option';
    case TruncateTable = 'truncate_table';
    case Dml = 'dml';
    case SetLockTimeout = 'set_lock_timeout';
    case Other = 'other';
}
