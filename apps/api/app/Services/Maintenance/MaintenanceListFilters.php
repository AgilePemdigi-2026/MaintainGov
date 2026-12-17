<?php

namespace App\Services\Maintenance;

use Illuminate\Database\Query\Builder;

/** Apply list filters before pagination; all search values are bound parameters. */
final class MaintenanceListFilters
{
    public static function apply(Builder $query, ?string $search, ?string $category, ?string $module, ?string $severity, bool $joined = false): void
    {
        $prefix = $joined ? 'mc.' : '';
        foreach (['kategori' => $category, 'modul' => $module, 'severity' => $severity] as $column => $value) {
            if ($value !== null && trim($value) !== '') {
                $query->whereRaw('LOWER('.$prefix.$column.') = ?', [mb_strtolower(trim($value), 'UTF-8')]);
            }
        }
        $term = mb_strtolower(trim($search ?? ''), 'UTF-8');
        if ($term === '') {
            return;
        }
        // Treat SQL LIKE metacharacters literally. ESCAPE syntax is portable across SQLite/MySQL.
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->where(function (Builder $nested) use ($prefix, $joined, $term, $pattern): void {
            $nested->whereRaw('LOWER('.$prefix."judul_issue) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw('LOWER('.$prefix."modul) LIKE ? ESCAPE '!'", [$pattern]);
            if (preg_match('/^(?:(case|bklg)-)?([0-9]{1,18})$/D', $term, $matches)) {
                $id = (int) $matches[2];
                if ($matches[1] !== 'bklg') {
                    $nested->orWhere($prefix.'case_id', $id);
                }
                if ($joined && $matches[1] !== 'case') {
                    $nested->orWhere('mb.backlog_id', $id);
                }
            }
        });
    }

    /** Return complete option values rather than only those on the current page. */
    public static function options(Builder $query, string $column): array
    {
        return (clone $query)->reorder()->select($column)->whereNotNull($column)
            ->where($column, '!=', '')->distinct()->orderBy($column)->pluck($column)->values()->all();
    }
}
