window.initQuillEditor = function(statePath, content) {

    const safeStatePath = statePath.replace(/\./g, '-'); // vervangt alle punten door koppelteken

    const init = function() {
        var quill = new Quill(`#editor-${safeStatePath}`, {
            theme: 'snow',

        });

        // Update het veld bij wijzigingen
        quill.on('text-change', function () {
            const content = quill.root.innerHTML;
            const inputElement = document.getElementById(`quill-content-${safeStatePath}`);
            inputElement.value = content;
            inputElement.dispatchEvent(new Event('input')); // Dit zorgt dat Livewire de update oppikt
            // document.getElementById(`quill-content-${safeStatePath}`).value = quill.root.innerHTML;
            // Livewire.emit('updateState', statePath, quill.root.innerHTML);
        });

        quill.clipboard.dangerouslyPasteHTML(0, content);



        // Download als DOCX knop
        document.getElementById(`download-docx-${safeStatePath}`).addEventListener('click', async () => {
            try {
                // Haal de HTML-content op uit de Quill-editor
                const htmlContent = quill.root.innerHTML;

                // Voer de POST-request uit naar de backend
                const response = await fetch('/document/html_to_doc', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                    },
                    body: JSON.stringify({
                        html: htmlContent,
                        id: recordId
                    })
                });

                // Controleer of de response succesvol was
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }

                // Haal de blob (het document) op
                const blob = await response.blob();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'document.docx';
                document.body.appendChild(a);
                a.click();
                a.remove();

                // Revoke de object URL na een korte periode om geheugen vrij te maken
                setTimeout(() => window.URL.revokeObjectURL(url), 100);
            } catch (error) {
                console.error('Error during document download:', error);
                // Optioneel: geef de gebruiker een melding, bv. met een alert of een toast
                alert('Er is een fout opgetreden bij het downloaden van het document. Probeer het opnieuw.');
            }
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
};
