@component('mail::message')
{{ $message }}

{{ __('Thank you for using :app.', ['app' => config('app.name')]) }}
@endcomponent
