<!doctype html>
<html lang="en">
<body style="margin:0;background:#f2f5f9;color:#19304a;font:15px/1.5 Arial,sans-serif">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td align="center" style="padding:22px 10px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:650px;background:#fff;border:1px solid #dce4ef">
<tr><td style="background:#132e50;color:white;padding:24px">
<div style="font-size:13px;color:#bbd9ff">{{ $company }}</div>
<h1 style="font-size:23px;margin:5px 0">Daily cash report</h1>
<div style="font-size:14px">{{ $heading }}</div>
</td></tr>
<tr><td style="padding:12px 22px">
<table width="100%" cellpadding="0" cellspacing="0" style="font-size:14px">
@foreach ($rows as $row)
    @php
        $item = str_starts_with($row, '• ');
        $parts = explode(' · ', $row, 2);
        $balance = str_starts_with($row, 'Remaining cash');
    @endphp
    @if (count($parts) === 2 && !str_starts_with($row, 'Cancelled or reversed'))
        <tr style="{{ $balance ? 'background:#e5f6f0;color:#075a45;font-weight:bold' : '' }}">
            <td style="padding:9px 6px;border-bottom:1px solid #e4ebf3">{{ $item ? $parts[1] : $parts[0] }}</td>
            <td align="right" style="padding:9px 6px;border-bottom:1px solid #e4ebf3">{{ $item ? substr($parts[0], strlen('• ')) : $parts[1] }}</td>
        </tr>
    @else
        <tr><td colspan="2" style="padding:15px 6px 6px;font-weight:bold;color:#234d7b">{{ $row }}</td></tr>
    @endif
@endforeach
</table>
</td></tr>
<tr><td style="padding:16px 24px;background:#f8fafc;font-size:12px;color:#51667f">
Based on posted company fund movements in Manila time. Unpaid requests are excluded.
Please check any differences against Company Fund History.<br>
Confidential · For authorized finance personnel only
</td></tr>
</table>
</td></tr></table>
</body>
</html>
