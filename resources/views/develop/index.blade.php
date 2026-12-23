@php use App\Http\Controllers\DevelopController; @endphp
@extends('layouts.main')

@section('title', 'Develop')

@section('content')

    @php
        // An empty assignee filter would mean the user's own tickets, so "everyone" is always spelled out.
        $listUrl = fn(array $assignees, array $statuses, ?string $project) => route('develop.index', array_filter([
            'assignee' => $assignees === [] ? DevelopController::EVERYONE : ($assignees === [$me] ? null : implode(',', $assignees)),
            'project' => $project,
            'status' => array_values($statuses),
        ]));
        $toggle = fn(array $selected, string $value) => in_array($value, $selected, true)
            ? array_values(array_diff($selected, [$value]))
            : [...$selected, $value];
    @endphp

    {{-- Assignees and statuses: click to select, click again to deselect; several can be selected. --}}
    <div class="counters">
        @foreach($assignees as $id => $assignee)
            @php $isSelected = in_array((string) $id, $selectedAssignees, true); @endphp
            <a class="counter @if($isSelected) is-selected @endif"
               href="{{ $listUrl($toggle($selectedAssignees, (string) $id), $selectedStatuses, $project) }}"
               @if($isSelected) aria-current="true" @endif
               title="{{ $assignee['name'] }}: {{ $assignee['count'] }} {{ $assignee['count'] === 1 ? 'ticket' : 'tickets' }}">
                @if($assignee['avatar'])
                    <img class="avatar" src="{{ $assignee['avatar'] }}" alt="{{ $assignee['name'] }}">
                @elseif((string) $id === DevelopController::UNASSIGNED)
                    @include('partials.unassigned-avatar')
                @else
                    <span class="counter-name">{{ $assignee['name'] }}</span>
                @endif
                {{ $assignee['count'] }}
            </a>
        @endforeach
    </div>

    <form class="review-filters" method="get" action="{{ route('develop.index') }}">
        <input type="hidden" name="assignee" value="{{ implode(',', $selectedAssignees) ?: DevelopController::EVERYONE }}">
        @foreach($selectedStatuses as $status)
            <input type="hidden" name="status[]" value="{{ $status }}">
        @endforeach
        <div class="select is-small">
            <select name="project" aria-label="Project">
                <option value="">All projects</option>
                @foreach($projects as $key => $label)
                    <option value="{{ $key }}" @selected($project === $key)>{{ $label }} {{ $projectCounts[$key] ?? 0 }}</option>
                @endforeach
            </select>
        </div>
        <noscript><button class="button is-small" type="submit">Filter</button></noscript>
        @foreach($statuses as $key => $status)
            @php $isSelected = in_array((string) $key, $selectedStatuses, true); @endphp
            <a class="button is-small is-rounded @if($isSelected) is-link @endif"
               href="{{ $listUrl($selectedAssignees, $toggle($selectedStatuses, (string) $key), $project) }}"
               @if($isSelected) aria-current="true" @endif>{{ $status['name'] }} {{ $status['count'] }}</a>
        @endforeach
        @if($me !== null && $selectedAssignees !== [$me])
            <a class="button is-small is-text" href="{{ $listUrl([$me], $selectedStatuses, $project) }}">My tickets</a>
        @endif
        @if($selectedAssignees || $selectedStatuses || $project !== null)
            <a class="button is-small is-text" href="{{ $listUrl([], [], null) }}">Show all</a>
        @endif
    </form>

    <div>
        <table class="reviews">
            @foreach($tickets as $ticket)
                <tr>
                    <td class="nowrap">
                        {{ $ticket->key }}
                        @can(\App\Auth\Permission::TICKETS_DEVELOP)
                            <button type="button" class="copy-prompt js-copy"
                                    data-copy="Develop ticket {{ $ticket->getUrl() }} with the reviewer MCP: start with develop_ticket, passing it that link, and follow the procedure it gives."
                                    title="Copy a prompt for an AI agent to develop {{ $ticket->key }} with the reviewer MCP"
                                    aria-label="Copy AI develop prompt for {{ $ticket->key }}">
                                <svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true">
                                    <rect x="5" y="5" width="9" height="9" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/>
                                    <path d="M11 5V3.5A1.5 1.5 0 0 0 9.5 2h-6A1.5 1.5 0 0 0 2 3.5v6A1.5 1.5 0 0 0 3.5 11H5" fill="none" stroke="currentColor" stroke-width="1.5"/>
                                </svg>
                            </button>
                        @endcan
                    </td>
                    <td class="ticket-summary">
                        <a href="{{ $ticket->getUrl() }}" target="_blank" rel="noopener noreferrer">{{ $ticket->summary ?? $ticket->key }}</a>
                    </td>
                    <td class="nowrap">{{ $ticket->type }}</td>
                    <td class="nowrap">{{ $ticket->priority }}</td>
                    <td class="nowrap"><span class="tag">{{ $ticket->status }}</span></td>
                    <td class="nowrap">{{ $ticket->issue_updated_on?->diffForHumans() }}</td>
                    <td class="nowrap">
                        @if($avatar = $ticket->assignee['avatarUrls']['48x48'] ?? null)
                            <img class="avatar" src="{{ $avatar }}"
                                 alt="{{ $ticket->assignee['displayName'] ?? '' }}"
                                 title="{{ $ticket->assignee['displayName'] ?? '' }}">
                        @elseif(!$ticket->assignee)
                            @include('partials.unassigned-avatar')
                        @else
                            {{ $ticket->assignee['displayName'] ?? '' }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
        Total {{ count($tickets) }} {{ count($tickets) === 1 ? 'ticket' : 'tickets' }}.
    </div>

@endsection
