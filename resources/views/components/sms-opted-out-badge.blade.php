{{-- Shown wherever staff might try to text a contact who texted STOP.
     Usage: <x-sms-opted-out-badge :contact="$contact" /> (renders nothing
     for a contact who hasn't opted out). --}}
@props(['contact'])

@if ($contact->hasOptedOutOfSms())
    <span {{ $attributes->merge(['class' => 'inline-flex items-center rounded-full bg-red-100 dark:bg-red-900/40 px-2 py-0.5 text-xs font-medium text-red-700 dark:text-red-300']) }}
          title="{{ __('Texted STOP on :date. They must text START to receive SMS again.', ['date' => $contact->sms_opted_out_at->format('M j, Y')]) }}">
        {{ __('Opted out of SMS') }}
    </span>
@endif
