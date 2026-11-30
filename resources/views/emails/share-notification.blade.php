@component('mail::message')
# {{ __('A file was shared with you') }}

{!! __('**:sender** shared ":item" with you on :app.', ['sender' => e($senderName), 'item' => e($itemName), 'app' => e(config('app.name'))]) !!}

@if($message)
> {{ $message }}
@endif

@component('mail::button', ['url' => $url])
{{ __('View / download') }}
@endcomponent

@if($expiresAt)
{{ __('This link expires on :date.', ['date' => $expiresAt->translatedFormat('d F Y, H:i')]) }}
@endif

{{ __('Thank you for using :app.', ['app' => config('app.name')]) }}
@endcomponent
