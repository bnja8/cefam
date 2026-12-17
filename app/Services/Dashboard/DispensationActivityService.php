<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Dashboard;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DispensationActivityService
{
    public const PERIODS = [
        'hoy' => ['label' => 'Hoy (por hora)', 'type' => 'hours', 'count' => 24],
        '7d' => ['label' => 'Últimos 7 días', 'type' => 'days', 'count' => 7],
        '30d' => ['label' => 'Últimos 30 días', 'type' => 'days', 'count' => 30],
        '1m' => ['label' => 'Mes actual', 'type' => 'months', 'count' => 1],
        '3m' => ['label' => 'Últimos 3 meses', 'type' => 'months', 'count' => 3],
        '6m' => ['label' => 'Últimos 6 meses', 'type' => 'months', 'count' => 6],
        '12m' => ['label' => 'Últimos 12 meses', 'type' => 'months', 'count' => 12],
    ];

    public function __construct(private readonly SedeContext $sedeContext) {}

    public function series(Usuario $user, string $periodKey, Carbon $today): Collection
    {
        $sedeId = $this->sedeContext->currentSedeId($user);
        $scope = $sedeId === null ? 'all-'.$user->getAuthIdentifier() : (string) $sedeId;

        return Cache::remember(
            'dashboard.activity.v5.'.$scope.'.'.$periodKey.'.'.$today->toDateString(),
            now()->addMinutes(10),
            fn (): Collection => $this->querySeries($user, $periodKey, $today),
        );
    }

    private function querySeries(Usuario $user, string $periodKey, Carbon $today): Collection
    {
        ['type' => $type, 'count' => $count] = self::PERIODS[$periodKey];
        $sqlite = DB::getDriverName() === 'sqlite';
        [$start, $bucket] = match ($type) {
            'hours' => [$today, $sqlite ? "strftime('%H', fecha_hora)" : "DATE_FORMAT(fecha_hora, '%H')"],
            'days' => [$today->copy()->subDays($count - 1), 'DATE(fecha_hora)'],
            'months' => [$today->copy()->startOfMonth()->subMonths($count - 1), $sqlite
                ? "strftime('%Y-%m', fecha_hora)"
                : "DATE_FORMAT(fecha_hora, '%Y-%m')"],
        };

        $totals = $this->sedeContext->scope(DB::table('entregas'), 'entregas.sede_id', $user)
            ->where('estado', 'CONFIRMADA')
            ->where('fecha_hora', '>=', $start->toDateString())
            ->where('fecha_hora', '<', $today->copy()->addDay()->toDateString())
            ->selectRaw("{$bucket} as periodo, COUNT(*) as total")
            ->groupByRaw($bucket)
            ->pluck('total', 'periodo');

        if ($type === 'hours') {
            return collect(range(0, $count - 1))->map(function (int $hour) use ($totals): array {
                $key = sprintf('%02d', $hour);
                $label = $key.':00';

                return ['label' => $label, 'date' => $label, 'total' => (int) $totals->get($key, 0)];
            });
        }

        return collect(range($count - 1, 0))->map(function (int $offset) use ($today, $type, $periodKey, $totals): array {
            if ($type === 'days') {
                $date = $today->copy()->subDays($offset);
                $key = $date->toDateString();
                $label = $periodKey === '7d' ? $date->translatedFormat('D') : $date->format('d');
            } else {
                $date = $today->copy()->startOfMonth()->subMonths($offset);
                $key = $date->format('Y-m');
                $label = $date->translatedFormat('M');
            }

            return ['label' => $label, 'date' => $key, 'total' => (int) $totals->get($key, 0)];
        });
    }
}
