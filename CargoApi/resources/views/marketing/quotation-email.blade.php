<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;background:#f1f6fb;color:#172d43;font:16px/1.6 Arial,sans-serif">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
    <tr><td align="center" style="padding:24px 12px">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border:1px solid #d8e4ee">
            <tr><td style="background:#103f70;color:#fff;padding:22px 24px;border-left:5px solid #bb321e">
                <p style="font-size:13px;letter-spacing:.5px;margin:0 0 6px">{{ $company }}</p>
                <h1 style="font-size:22px;line-height:1.3;margin:0">{{ $caption }}</h1>
            </td></tr>
            <tr><td style="padding:24px">
                <p style="margin:0 0 16px">{{ $greeting }}</p>
                @foreach (preg_split('/\R+/u', $body) as $paragraph)
                    <p style="margin:0 0 16px">{{ $paragraph }}</p>
                @endforeach
                <table aria-label="Quotation summary" width="100%" cellspacing="0" cellpadding="0" style="background:#eff6fc;font-size:14px">
                    @foreach (['Service' => $service, 'Reference' => $reference, 'Valid until' => $validUntil, 'Quotation total' => $total] as $label => $value)
                        @if ($value)
                            <tr>
                                <th align="left" style="padding:9px 12px;border-bottom:1px solid #dae6f0;font-weight:normal">{{ $label }}</th>
                                <td align="right" style="padding:9px 12px;border-bottom:1px solid #dae6f0;color:#103f70;overflow-wrap:anywhere"><strong>{{ $value }}</strong></td>
                            </tr>
                        @endif
                    @endforeach
                </table>
                <p style="margin:22px 0 0">Kind regards,<br><strong>{{ $company }}</strong>
                    @if ($contact)
                        <br><a style="color:#15589c" href="mailto:{{ $contact }}">{{ $contact }}</a>
                    @endif
                </p>
            </td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
