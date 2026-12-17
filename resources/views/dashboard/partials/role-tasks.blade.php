{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@if ($workTasks !== [])
    <section class="dashboard-role-tasks" aria-labelledby="role-tasks-title">
        <div class="dashboard-role-tasks-header">
            <div>
                <h2 id="role-tasks-title">Tu jornada de hoy</h2>
                <p>Colas y acciones disponibles para tu perfil en {{ $dashboardScopeLabel ?? 'tu sede' }}.</p>
            </div>
            <span class="dashboard-role-tasks-date">{{ now()->translatedFormat('l d \\d\\e F') }}</span>
        </div>
        <ul class="dashboard-role-task-list">
            @foreach ($workTasks as $task)
                <li @class([
                    'dashboard-role-task',
                    'dashboard-role-task-'.$task['tone'],
                    'dashboard-role-task-pending' => $task['count'] !== null && $task['count'] > 0,
                ])>
                    <span class="dashboard-role-task-icon" aria-hidden="true">
                        <i class="fa-solid {{ $task['icon'] }}"></i>
                    </span>
                    <span class="dashboard-role-task-copy">
                        <strong>{{ $task['title'] }}</strong>
                        <small>{{ $task['description'] }}</small>
                    </span>
                    @if ($task['count'] !== null)
                        <span @class(['dashboard-role-task-count', 'dashboard-role-task-count-pending' => $task['count'] > 0])>
                            @if ($task['count'] > 0)
                                <strong>{{ number_format($task['count'], 0, ',', '.') }}</strong>
                                <small>{{ $task['count'] === 1 ? 'pendiente' : 'pendientes' }}</small>
                            @else
                                <small>Sin pendientes</small>
                            @endif
                        </span>
                    @endif
                    <a class="dashboard-role-task-action" href="{{ $task['url'] }}">
                        {{ $task['action'] }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
