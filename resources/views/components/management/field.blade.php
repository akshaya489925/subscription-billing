@props(['name', 'label', 'value' => null, 'type' => 'text', 'inputmode' => null, 'maxlength' => null])

@php($current = old($name, $value))
<label class="form-label" for="{{ $name }}">{{ $label }}</label>
<input class="form-control @error($name) is-invalid @enderror" type="{{ $type }}" id="{{ $name }}" name="{{ $name }}"
       value="{{ is_scalar($current) ? $current : '' }}" required
       @if($inputmode !== null) inputmode="{{ $inputmode }}" @endif
       @if($maxlength !== null) maxlength="{{ $maxlength }}" @endif
       @error($name) aria-invalid="true" @enderror>
