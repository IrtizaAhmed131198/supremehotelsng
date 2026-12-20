<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:9px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #ddd;padding:5px}th{background:#eef2ff}h1{font-size:18px;color:#3730a3}</style></head><body>
<h1>@lang('hms::lang.hr_title'): @lang('hms::lang.hr_'.$data['filters']['report'])</h1><p>{{ $data['filters']['date_from'] }} — {{ $data['filters']['date_to'] }} · {{ $data['generated_at'] }}</p>
<p>{{ $data['timezone'] }} · {{ $data['notes'] }}</p>
<p>@foreach($data['filters'] as $key=>$value)@if($value!==null && $value!==''){{ $key }}: {{ $value }} · @endif @endforeach</p>
<p>@foreach($data['metrics'] as $key=>$value){{ $key }}: {{ $value??'—' }} · @endforeach</p>
<table><thead><tr>@foreach($data['headers'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead><tbody>@foreach($data['rows'] as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach</tbody></table>
</body></html>
