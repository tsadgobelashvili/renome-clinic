<div style="max-height:500px;overflow:auto;font-size:12px">
@foreach($rows as $row)<pre style="white-space:pre-wrap;border-bottom:1px solid #ddd">{{ json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>@endforeach
</div>
