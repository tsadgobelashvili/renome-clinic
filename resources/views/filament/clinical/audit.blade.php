<div style="font-size:12px">
    @foreach(app(\App\Services\ClinicalCorrectionPresentation::class)->present($audits) as $audit)
        <details><summary>{{ $audit['date'] }} · {{ $audit['actor'] }}</summary>
            <p>მიზეზი: {{ $audit['reason'] }}</p>
            <table style="width:100%;text-align:left"><thead><tr><th>კლინიკური ველი</th><th>წინა მნიშვნელობა</th><th>ახალი მნიშვნელობა</th></tr></thead><tbody>
            @foreach($audit['changes'] as $change)<tr><td>{{ $change['field'] }}</td><td style="white-space:pre-wrap">{{ $change['before'] }}</td><td style="white-space:pre-wrap">{{ $change['after'] }}</td></tr>@endforeach
            </tbody></table>
        </details>
    @endforeach
</div>
