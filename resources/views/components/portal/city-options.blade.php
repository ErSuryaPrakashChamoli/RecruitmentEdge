{{-- City suggestions for a plain input with list="city-options": the same list as the staff forms' City dropdown. --}}
<datalist id="city-options">
    @foreach (\App\Filament\Support\ProfileOptionSelect::cities() as $city)
        <option value="{{ $city }}"></option>
    @endforeach
</datalist>
