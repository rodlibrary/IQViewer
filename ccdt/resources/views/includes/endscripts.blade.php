<!-- App Scripts -->
{{-- Classic (non-module) script so jQuery is global before equalheight.js runs; see vite.config.js --}}
<script src="{{ \Illuminate\Support\Facades\Vite::asset('resources/assets/js/app.js') }}"></script>
<script src="{{ asset('js/equalheight.js') }}"></script>
