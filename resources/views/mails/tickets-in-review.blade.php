@php
    // Characters that would break a table cell or a link in markdown.
    $text = fn(string $text) => str_replace(['|', '[', ']'], ['\|', '\[', '\]'], $text);
@endphp
@component('mail::message')
# {{ $user['nickname'] }}, {{ count($user['tickets']) }} {{ count($user['tickets']) === 1 ? 'ticket is' : 'tickets are' }} waiting for you

These tickets are in review and assigned to you.

@component('mail::table')
| Authors       | Ticket        | Pull requests | Updated  |
| ------------- | ------------- | ------------- | --------:|
@foreach($user['tickets'] as $ticket)
| @foreach($ticket->getAuthors() as $author)<img style="width: 30px; border-radius: 50%;" src="{{ $author['links']['avatar']['href'] }}" alt="{{ $author['nickname'] }}" title="{{ $author['nickname'] }}"> @endforeach | [{{ $ticket->getIssueKey() }} {{ $text($ticket->getTitle()) }}]({{ $ticket->getUrl() }}) | @foreach($ticket->getPullRequests() as $pullRequest)@if($pullRequest->getLastPipelineState())<img src="{{ url($pullRequest->getLastPipelineState() . '.png') }}" alt="{{ $pullRequest->getLastPipelineState() }}" title="{{ $pullRequest->getLastPipelineState() }}"> @endif[{{ $pullRequest->getRepository() }} #{{ $pullRequest->getData()['id'] }}]({{ $pullRequest->getData()['links']['html']['href'] }})<br>@endforeach | {{ $ticket->getUpdatedOn()?->diffForHumans() }} |
@endforeach
@endcomponent

* If you are owner of pull request, and you have done with all requested changes write 'Needs review' as comment.

Thanks,<br>
{{ config('app.name') }}
@endcomponent
