<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>New case {{ $caseNumber }} has been created</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;padding:24px 0;">
    <tr>
        <td align="center">
            <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;">
                <tr>
                    <td style="background:#0f766e;padding:24px 32px;color:#ffffff;">
                        <div style="font-size:13px;letter-spacing:1px;text-transform:uppercase;opacity:.85;">RAD Dental</div>
                        <div style="font-size:22px;font-weight:bold;margin-top:6px;">A new case has been created</div>
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px 32px;font-size:15px;line-height:1.6;">
                        <p style="margin:0 0 14px;">Hello,</p>
                        <p style="margin:0 0 14px;">
                            Good news: <strong>{{ $submittedBy ?? 'a client' }}</strong>@if($submittedByRole) ({{ $submittedByRole }})@endif
                            has just submitted case <strong>{{ $caseNumber }}</strong>.
                            Thank you for keeping things moving. Everything you need to get started is below.
                        </p>

                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0;border:1px solid #e5e7eb;border-radius:6px;font-size:14px;">
                            <tr><td style="padding:8px 14px;color:#6b7280;width:38%;">Case ID</td><td style="padding:8px 14px;"><strong>{{ $caseNumber }}</strong></td></tr>
                            @if($clientName)<tr><td style="padding:8px 14px;color:#6b7280;border-top:1px solid #e5e7eb;">Client</td><td style="padding:8px 14px;border-top:1px solid #e5e7eb;">{{ $clientName }}</td></tr>@endif
                            @if($service)<tr><td style="padding:8px 14px;color:#6b7280;border-top:1px solid #e5e7eb;">Service</td><td style="padding:8px 14px;border-top:1px solid #e5e7eb;">{{ $service }}</td></tr>@endif
                            @if($output)<tr><td style="padding:8px 14px;color:#6b7280;border-top:1px solid #e5e7eb;">Output</td><td style="padding:8px 14px;border-top:1px solid #e5e7eb;">{{ $output }}</td></tr>@endif
                            @if($dueDate)<tr><td style="padding:8px 14px;color:#6b7280;border-top:1px solid #e5e7eb;">Due date</td><td style="padding:8px 14px;border-top:1px solid #e5e7eb;">{{ $dueDate }}</td></tr>@endif
                            <tr><td style="padding:8px 14px;color:#6b7280;border-top:1px solid #e5e7eb;">Prescription items</td><td style="padding:8px 14px;border-top:1px solid #e5e7eb;">{{ $itemCount }}</td></tr>
                        </table>

                        <p style="margin:0 0 22px;">
                            <a href="{{ $caseUrl }}" style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:6px;font-weight:bold;">Open case in dashboard</a>
                        </p>

                        <h2 style="font-size:16px;margin:26px 0 8px;">Case files</h2>
                        @if(count($files) > 0)
                            <p style="margin:0 0 10px;font-size:13px;color:#6b7280;">
                                Each link opens the file straight away, with no login needed: images and PDFs display in your browser and other file types
                                download automatically. Files marked “Attached” are also included with this email.
                            </p>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-collapse:collapse;">
                                @foreach($files as $row)
                                    <tr>
                                        <td style="padding:10px 0;border-top:1px solid #e5e7eb;">
                                            <div style="font-weight:bold;">{{ $row['label'] }}</div>
                                            <div style="color:#6b7280;font-size:13px;">{{ $row['file']->original_name }} · {{ $row['size'] }}</div>
                                            <div style="font-size:12px;margin-top:2px;color:{{ $row['attached'] ? '#0f766e' : '#b45309' }};">
                                                {{ $row['attached'] ? 'Attached to this email' : 'Too large to attach, please use the link' }}
                                            </div>
                                        </td>
                                        <td align="right" style="padding:10px 0;border-top:1px solid #e5e7eb;white-space:nowrap;vertical-align:middle;">
                                            <a href="{{ $row['url'] }}" style="color:#0f766e;font-weight:bold;text-decoration:none;">View file &rarr;</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </table>
                            @if($zipUrl)
                                <p style="margin:16px 0 0;font-size:14px;">
                                    <a href="{{ $zipUrl }}" style="color:#0f766e;font-weight:bold;">Download all files (.zip)</a>
                                </p>
                            @endif
                        @else
                            <p style="margin:0;color:#6b7280;">No files were uploaded with this case.</p>
                        @endif

                        <p style="margin:28px 0 0;">Warm regards,<br>RAD Dental Team</p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 32px;background:#f9fafb;font-size:12px;color:#9ca3af;">
                        This is an automatic notification. The file links are private and stay valid for {{ $linkDays }} days.
                        Anyone who has this email can open them, so please don&rsquo;t forward it.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
