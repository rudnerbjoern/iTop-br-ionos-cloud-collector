<?php

/**
 * Create and inspect objects and synchronization replicas in the disposable iTop database.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests;

use DBObjectSearch;
use DBObjectSet;
use MetaModel;
use RuntimeException;

/** Fail the test without exposing connection credentials. */
function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** Return the sole object matching the supplied fixture criteria. */
function one(string $oql, array $parameters = [])
{
    $set = new DBObjectSet(DBObjectSearch::FromOQL($oql), [], $parameters);
    verify($set->Count() === 1, "Expected one object for $oql.");
    return $set->Fetch();
}

/** Create a fixture object in the disposable installation. */
function createFixtureObject(string $class, array $fields): int
{
    $object = MetaModel::NewObject($class);
    foreach ($fields as $field => $value) {
        $object->Set($field, $value);
    }
    $object->DBInsert();
    return (int) $object->GetKey();
}

/** Return sorted external-key values from a native linked set on a freshly loaded CI. */
function linkedFixtureIds(string $class, int $id, string $list, string $column): array
{
    $values = array_map('intval', MetaModel::GetObject($class, $id)->Get($list)->GetColumnAsArray($column));
    sort($values, SORT_NUMERIC);
    return $values;
}

/** Check which fields iTop locks through a reservation's native replica. */
function verifyFixtureFieldLocks(\DBObject $object, array $fields, bool $locked): void
{
    foreach ($fields as $code) {
        $reasons = [];
        $flags = $object->GetSynchroReplicaFlags($code, $reasons);
        verify((($flags & OPT_ATT_SLAVE) !== 0) === $locked, 'Unexpected synchronization lock for '.get_class($object).'.'.$code);
    }
}

/** Query every native replica for a CI or relationship, including manually owned records. */
function fixtureReplicas(string $class, int $destination): DBObjectSet
{
    return new DBObjectSet(DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id'),
        [], ['class' => $class, 'id' => $destination]);
}

/** Age a replica on the disposable target relative to the database clock. */
function expireFixtureReplica(string $class, int $id, int $interval): string
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', compact('class', 'id'));
    $cutoff = \SynchroExecution::GetDataBaseCurrentDateTime();
    $cutoff->modify('-'.($interval + 120).' seconds');
    $timestamp = $cutoff->format('Y-m-d H:i:s');
    $replica->Set('status_last_seen', $timestamp);
    $replica->DBUpdate();
    return $timestamp;
}

/** Verify the source binding and stable provider key in iTop's native replica table. */
function verifyNativeReplica(string $class, int $id, string $expectedKey): void
{
    $replica = one('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id', ['class' => $class, 'id' => $id]);
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $data = $replica->LoadExtendedDataFromTable($source->GetDataTable());
    verify($source->Get('scope_class') === $class && $source->Get('reconciliation_policy') === 'use_attributes'
        && $source->Get('delete_policy') === 'ignore' && $replica->Get('status') === 'synchronized'
        && $data['primary_key'] === $expectedKey, "Unexpected native source, policy or replica key for $class.");
}
