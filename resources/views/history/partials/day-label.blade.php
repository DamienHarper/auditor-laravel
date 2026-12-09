{{-- Heading of the day of a date, in the timezone of the date (the viewer timezone): today, yesterday, or the date. --}}@php $day = $date->format('Y-m-d'); @endphp
@if ($day === new DateTimeImmutable('now', $date->getTimezone())->format('Y-m-d'))
{{ __('auditor::viewer.audit.history.today') }}
@elseif ($day === new DateTimeImmutable('yesterday', $date->getTimezone())->format('Y-m-d'))
{{ __('auditor::viewer.audit.history.yesterday') }}
@else
{{ mb_ucfirst($auditor->formatDate($date, 'full')) }}
@endif
