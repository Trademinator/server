@foreach ($documents as $document)
    <div class="space-y-2">
        <label class="guide-check flex items-start gap-3 rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">
            <input class="mt-1 size-5 shrink-0" type="checkbox" @required($required ?? true) @disabled($accepted ?? false)
                name="accept[{{ $document }}]" value="{{ App\Domain\Commercial\DocumentAcceptance::digest($document) }}"
                @checked(($accepted ?? false) || old('accept.'.$document) === App\Domain\Commercial\DocumentAcceptance::digest($document))>
            <span>
                <strong class="mb-3 block">I accept the {{ $document }} disclosure.</strong>
                <span class="block">{{ App\Domain\Commercial\DocumentAcceptance::DOCUMENTS[$document] }}</span>
            </span>
        </label>
        @error('accept.'.$document)<p role="alert" class="text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
    </div>
@endforeach
