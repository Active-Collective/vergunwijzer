@props([
    'statePath',
])

@php
    $safeStatePath = str_replace('.', '-', $getStatePath());
    $record_id = null;
    $record = $getRecord();
    if ($record) {
        $record_id = $record->id;
    }
@endphp


<div wire:ignore>
    <link href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css" rel="stylesheet" integrity="sha384-ecIckRi4QlKYya/FQUbBUjS4qp65jF/J87Guw5uzTbO1C1Jfa/6kYmd6dXUF6D7i" crossorigin="anonymous">
    @vite('resources/css/quill-editor.css')
    <div class="editor-container">
        <div id="toolbar-{{ $safeStatePath }}"></div>
        <div id="editor-{{ $safeStatePath }}"></div>
    </div>

    <div style="width: 100%; display: flex; justify-content: center;">
        <button type="button" id="download-docx-{{ $safeStatePath }}" style=" margin: 24px auto 6px; --c-400:var(--primary-400);--c-500:var(--primary-500);--c-600:var(--primary-600);" class="fi-btn relative grid-flow-col items-center justify-center font-semibold outline-none transition duration-75 focus-visible:ring-2 rounded-lg fi-color-custom fi-btn-color-primary fi-color-primary fi-size-md fi-btn-size-md gap-1.5 px-3 py-2 text-sm inline-grid shadow-sm bg-custom-600 text-white hover:bg-custom-500 focus-visible:ring-custom-500/50 dark:bg-custom-500 dark:hover:bg-custom-400 dark:focus-visible:ring-custom-400/50 fi-ac-action fi-ac-btn-action">
            Download DOCX
        </button>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.js" integrity="sha384-utBUCeG4SYaCm4m7GQZYr8Hy8Fpy3V4KGjBZaf4WTKOcwhCYpt/0PfeEe3HNlwx8" crossorigin="anonymous"></script>
    @vite('resources/js/quill-editor.js')
    <script>
        var recordId = @json($record_id);
        var quillInitialContent = @json($getFileContents());
        var cleanContent = quillInitialContent.replace(/<br\s*\/?>\s+/g, "<br/>");
        window.addEventListener('load', () => {
            initQuillEditor(@json($getStatePath()), cleanContent);
        });
    </script>
</div>
<input type="hidden" name="{{ $getStatePath() }}" wire:model.live="{{ $getStatePath() }}" id="quill-content-{{ $safeStatePath }}" >
