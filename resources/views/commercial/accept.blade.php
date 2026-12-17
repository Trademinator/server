@foreach ($documents as $document)
    <label class="guide-check">
        <input type="checkbox" required name="accept[{{ $document }}]" value="{{ App\Domain\Commercial\DocumentAcceptance::digest($document) }}">
        <strong>I accept the {{ $document }} disclosure.</strong>
        {{ App\Domain\Commercial\DocumentAcceptance::DOCUMENTS[$document] }}
    </label>
    @error('accept.'.$document)<p role="alert">{{ $message }}</p>@enderror
@endforeach
