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

/**
 * Fail the test without exposing connection credentials.
 * @throws \RuntimeException If a fixture check fails.
 */
function Verify(bool $bOk, string $sMessage): void
{
    if (!$bOk) {
        throw new RuntimeException($sMessage);
    }
}

/**
 * Return the sole object matching the supplied fixture criteria.
 *
 * @param array<string,mixed> $aParameters
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function One(string $sOql, array $aParameters = []): \DBObject
{
    if (!$sOql) {
        throw new RuntimeException('Expected a fixture query.');
    }
    $set = new DBObjectSet(DBObjectSearch::FromOQL($sOql), [], $aParameters);
    Verify($set->Count() === 1, "Expected one object for $sOql.");
    return FetchFixture($set);
}

/**
 * Create a fixture object in the disposable installation.
 *
 * @param array<string,mixed> $aFields
 */
function CreateFixtureObject(string $sClass, array $aFields): int
{
    $object = MetaModel::NewObject($sClass);
    foreach ($aFields as $field => $value) {
        $object->Set($field, $value);
    }
    $object->DBInsert();
    return (int) $object->GetKey();
}

/**
 * Return sorted external-key values from a native linked set on a freshly loaded CI.
 *
 * @return list<int>
 */
function LinkedFixtureIds(string $sClass, int $iId, string $sList, string $sColumn): array
{
    $values = array_map('intval', MetaModel::GetObject($sClass, $iId)->Get($sList)->GetColumnAsArray($sColumn));
    sort($values, SORT_NUMERIC);
    return $values;
}

/**
 * Check which fields iTop locks through a reservation's native replica.
 *
 * @param list<string> $aFields
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyFixtureFieldLocks(\DBObject $object, array $aFields, bool $bLocked): void
{
    foreach ($aFields as $code) {
        $reasons = [];
        $flags = $object->GetSynchroReplicaFlags($code, $reasons);
        Verify(
            (($flags & OPT_ATT_SLAVE) !== 0) === $bLocked,
            'Unexpected synchronization lock for '.get_class($object).'.'.$code
        );
    }
}

/**
 * Query every native replica for a CI or relationship, including manually owned records.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 */
function FixtureReplicas(string $sClass, int $iDestination): DBObjectSet
{
    return new DBObjectSet(
        DBObjectSearch::FromOQL('SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id'),
        [],
        ['class' => $sClass, 'id' => $iDestination]
    );
}

/**
 * Age a replica on the disposable target relative to the database clock.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function ExpireFixtureReplica(string $sClass, int $iId, int $iInterval): string
{
    $replica = One(
        'SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
        ['class' => $sClass, 'id' => $iId]
    );
    $cutoff = \SynchroExecution::GetDataBaseCurrentDateTime();
    $cutoff->modify('-'.($iInterval + 120).' seconds');
    $timestamp = $cutoff->format('Y-m-d H:i:s');
    $replica->Set('status_last_seen', $timestamp);
    $replica->DBUpdate();
    return $timestamp;
}

/**
 * Verify the source binding and stable provider key in iTop's native replica table.
 *
 * @throws \OQLException If iTop cannot parse the fixture query.
 * @throws \RuntimeException If a fixture check fails.
 */
function VerifyNativeReplica(string $sClass, int $iId, string $sExpectedKey): void
{
    $replica = One(
        'SELECT SynchroReplica WHERE dest_class = :class AND dest_id = :id',
        ['class' => $sClass, 'id' => $iId]
    );
    $source = MetaModel::GetObject('SynchroDataSource', $replica->Get('sync_source_id'));
    $data = ReplicaData($replica, $source->GetDataTable());
    Verify($source->Get('scope_class') === $sClass && $source->Get('reconciliation_policy') === 'use_attributes'
        && $source->Get('delete_policy') === 'ignore' && $replica->Get('status') === 'synchronized'
        && $data['primary_key'] === $sExpectedKey, "Unexpected native source, policy or replica key for $sClass.");
}

/**
 * Stage an existing source's CSV through iTop, leaving execution to the scenario.
 *
 * @param int $iSource Native synchronization source in the disposable installation.
 * @param string $sCsv Semicolon-separated fixture rows including their header.
 * @throws RuntimeException The native endpoint rejects the upload or reports import issues.
 */
function StageFixtureCsv(int $iSource, string $sCsv): void
{
    $oRequest = curl_init('http://127.0.0.1:8082/synchro/synchro_import.php?login_mode=form');
    curl_setopt_array($oRequest, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'auth_user' => 'admin', 'auth_pwd' => getenv('ITOP_TEST_ADMIN_PASSWORD'),
            'data_source_id' => $iSource, 'csvdata' => $sCsv,
            'separator' => ';', 'output' => 'summary', 'synchronize' => '0',
        ]),
    ]);
    $sResponse = curl_exec($oRequest);
    $iHttpStatus = curl_getinfo($oRequest, CURLINFO_RESPONSE_CODE);
    Verify(
        $iHttpStatus === 200 && is_string($sResponse)
        && preg_match('/#Issues \(before synchro\): 0\b/', strip_tags($sResponse)) === 1,
        "Native CSV import failed for source $iSource (HTTP $iHttpStatus)."
    );
}

/**
 * Load an isolated test configuration without network access.
 *
 * @throws \RuntimeException If a fixture check fails.
 */
function FixtureXml(string|false $sXml): \SimpleXMLElement
{
    if ($sXml === false || ($xml = simplexml_load_string($sXml, options: LIBXML_NONET)) === false) {
        throw new RuntimeException('Cannot read the fixture configuration.');
    }
    return $xml;
}

/**
 * Fetch the record that a fixture expects to be present.
 *
 * @throws \RuntimeException If a fixture check fails.
 */
function FetchFixture(DBObjectSet $set): \DBObject
{
    return $set->Fetch() ?: throw new RuntimeException('Expected a fixture record.');
}

/**
 * Read the native staging row for a known synchronization replica.
 * @return array<string,mixed>
 * @throws \RuntimeException If a fixture check fails.
 */
function ReplicaData(\DBObject $replica, string $sTable): array
{
    if (!$replica instanceof \SynchroReplica) {
        throw new RuntimeException('Expected a synchronization replica.');
    }
    $data = $replica->LoadExtendedDataFromTable($sTable);
    if (!is_array($data)) {
        throw new RuntimeException('Missing replica staging row.');
    }
    return $data;
}

/**
 * Resolve the target of an installed external key.
 *
 * @throws \RuntimeException If a fixture check fails.
 */
function FixtureKeyTarget(string $sClass, string $sField): string
{
    $field = MetaModel::GetAttributeDef($sClass, $sField);
    if (!$field instanceof \Combodo\iTop\Core\AttributeDefinition\AttributeExternalKey) {
        throw new RuntimeException("Expected an external key on $sClass.$sField.");
    }
    return $field->GetTargetClass();
}
