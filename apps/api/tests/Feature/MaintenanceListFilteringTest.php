<?php

namespace Tests\Feature;

class MaintenanceListFilteringTest extends Uc04Uc05TestCase
{
    public function test_lists_filter_before_pagination_and_return_correct_totals(): void
    {
        $first = $this->createIssue(['judul_issue' => 'Ordinary portal', 'modul' => 'Portal', 'priority_score' => 9.99]);
        $this->createIssue(['judul_issue' => 'Unrelated 100X portal', 'modul' => 'Portal', 'priority_score' => 8.50]);
        $target = $this->createIssue(['judul_issue' => 'Unique 100%_ literal', 'modul' => 'Rare module', 'kategori' => 'request', 'severity' => 'Low', 'priority_score' => 2.00]);
        $maintenance = $this->maintenance();
        $developer = $this->developer();
        foreach ([
            ['/api/v1/maintenance-cases', $maintenance, 'case_id', ['status' => 'Valid'], 'categories', 'request'],
            ['/api/v1/maintenance-backlog', $maintenance, 'backlog_id', [], 'modules', 'Rare module'],
            ['/api/v1/developer/maintenance-issues', $developer, 'backlog_id', [], null, null],
        ] as [$path, $actor, $idKey, $scope, $facet, $facetValue]) {
            $url = fn (array $query) => $path.'?'.http_build_query(array_merge($scope, $query));
            $initial = $this->actingAs($actor)->getJson($url(['per_page' => 1]));
            $initial->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 3)
                ->assertJsonPath('data.0.'.$idKey, $first[$idKey]);
            if ($facet !== null) {
                $this->assertContains($facetValue, $initial->json('meta.'.$facet));
            }
            foreach (['unique', 'RARE MODULE', '100%_', sprintf('CASE-%04d', $target['case_id'])] as $term) {
                $this->getJson($url(['per_page' => 1, 'search' => $term]))->assertOk()
                    ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.last_page', 1)
                    ->assertJsonPath('data.0.'.$idKey, $target[$idKey]);
            }
            $this->getJson($url(['per_page' => 1, 'search' => 'unique', 'severity' => 'HIGH']))
                ->assertOk()->assertJsonPath('meta.total', 0);
            $filter = $idKey === 'case_id' ? ['kategori' => 'REQUEST'] : ['modul' => 'RARE MODULE'];
            $this->getJson($url(array_merge($filter, ['per_page' => 1, 'severity' => 'LOW'])))
                ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.'.$idKey, $target[$idKey]);
            if ($idKey === 'backlog_id') {
                $this->getJson($url(['search' => sprintf('BKLG-%04d', $target['backlog_id'])]))
                    ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.backlog_id', $target['backlog_id']);
            }
            $this->getJson($url(['search' => str_repeat('x', 201)]))->assertUnprocessable();
        }
    }
}
