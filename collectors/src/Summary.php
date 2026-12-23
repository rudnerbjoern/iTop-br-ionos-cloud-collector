<?php

/**
 * Render snapshot coverage without revealing credentials or naming private resources.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

/**
 * Markdown coverage report for an IONOS inventory run.
 *
 * Responsibilities:
 * - Render per-route counts and scope coverage from the inventory report.
 *
 * Notes:
 * - Counts describe observations. A resource can appear on more than one route.
 *
 * @since 0.1.0
 */
final class Summary
{
    /**
     * Count row observations per resource route. A VM and its attached volume reference
     * can appear in several scopes; row counts therefore do not represent unique CIs.
     *
     * @param array{startedAt:string,finishedAt:string,complete:bool,scopes:list<array<array-key, mixed>>} $aReport
     *     Snapshot timestamps, overall completeness and observed resource scopes.
     * @return string Markdown report with observation counts and statuses grouped by product and collection.
     */
    public static function Markdown(array $aReport): string
    {
        $groups = [];
        foreach ($aReport['scopes'] as $scope) {
            $key = $scope['product'].'|'.$scope['template'];
            $groups[$key] ??= ['observations' => 0,'statuses' => []];
            $groups[$key]['observations'] += count($scope['items']);
            $status = $scope['status'];
            $groups[$key]['statuses'][$status] = ($groups[$key]['statuses'][$status] ?? 0) + 1;
        }
        ksort($groups);
        $coverage = $aReport['complete'] ? 'Complete for the requested scope' : 'Partial for the requested scope';
        $lines = ['# IONOS inventory coverage','', $coverage.'.',
            '', 'Started '.$aReport['startedAt'].'. Finished '.$aReport['finishedAt'].'.',
            '',
            'Counts are observations across regional endpoints, parent relationships and API versions.'
                .' The JSON report contains the individual scopes, resource IDs, properties and IP'
                .' observations.',
            '', '| Product | Resource collection | Observations | Scope results |','| --- | --- | ---: | --- |'];
        foreach ($groups as $key => $group) {
            [$product,$path] = explode('|', $key, 2);
            $statuses = [];
            foreach ($group['statuses'] as $name => $count) {
                $statuses[] = $name.' ('.$count.')';
            }
            $lines[] = '| '.$product.' | '.chr(96).$path.chr(96).' | '
                .$group['observations'].' | '.implode(', ', $statuses).' |';
        }
        return implode("\n", $lines)."\n";
    }
}
