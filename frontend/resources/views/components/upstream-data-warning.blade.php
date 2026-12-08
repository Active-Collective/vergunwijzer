@if($isTerminal ?? false)
    <p>
        De externe bron (DSO) heeft deze aanvraag niet meer beschikbaar, bijvoorbeeld omdat de aanvrager hem heeft
        ingetrokken. De regels kunnen hierdoor niet worden opgehaald.
    </p>
@else
    <p>
        De QuickScan kon niet alle externe gegevens ophalen. De beschikbare gegevens zijn opgeslagen,
        maar kunnen onvolledig zijn. Haal de data opnieuw op voordat je een advies genereert.
    </p>
@endif
