<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 0; }
        body { margin: 0; font-family: "{{ $bodyFont }}", "DejaVu Sans", sans-serif; }
        .sheet { position: relative; width: 810pt; height: 1012.5pt; overflow: hidden; background: #08264c; color: white; }
        .identity, .eyebrow, .role, .compensation, .location, .photo, .footer, .slash, .speed-line { position: absolute; }
        .identity { top: 0; left: 0; width: 810pt; height: 113pt; padding-top: 8pt; background: #f8fcff; color: #103f70; text-align: center; font-size: 26pt; font-weight: bold; }
        .identity img { max-width: 651pt; max-height: 104pt; }
        .slash { top: 121pt; left: -22pt; width: 53pt; height: 58pt; background: #e22b1c; transform: skewX(-36deg); }
        .slash.secondary { left: 36pt; width: 13pt; height: 58pt; background: #bd2519; }
        .speed-line { top: 148pt; width: 0; height: 0; border-top: 3pt solid transparent; border-bottom: 3pt solid transparent; }
        .speed-line.left { left: 119pt; border-right: 109pt solid #e22b1c; }
        .speed-line.right { right: 119pt; border-left: 109pt solid #e22b1c; }
        .eyebrow {
            top: 124pt; left: 82pt; width: 646pt; margin: 0; text-align: center; font-size: 36pt;
            font-weight: bold; letter-spacing: 1pt;
        }
        .role {
            top: {{ $headlineTop }}pt; left: 42pt; width: 726pt; height: 120pt; margin: 0; text-align: center;
            font-family: "{{ $headlineFont }}", sans-serif; font-weight: bold;
            font-style: {{ $headlineFont === 'Archivo' ? 'normal' : 'italic' }};
            font-size: {{ $headline['size'] }}pt; line-height: {{ $headline['lineHeight'] }}pt;
        }
        .role div, .location div { white-space: nowrap; }
        .compensation, .footer { text-align: center; }
        .compensation { top: 307pt; left: 44pt; width: 722pt; }
        .pay-banner { background: #b51d10; transform: skewX(-13deg); padding: 7pt 10pt; }
        .pay, .apply { transform: skewX(13deg); margin: 0; font-weight: bold; }
        .pay { white-space: nowrap; }
        .location {
            top: {{ $hiring['location_top'] }}pt; left: 54pt; width: 702pt; text-align: center;
            color: #e3f0ff; font-weight: bold; font-style: italic;
        }
        .pin { display: inline-block; position: relative; width: 20pt; height: 24pt; margin-right: 6pt; vertical-align: middle; }
        .pin-head { position: absolute; top: 0; left: 0; width: 20pt; height: 20pt; border-radius: 10pt; background: #f34737; }
        .pin-dot { position: absolute; top: 6pt; left: 6pt; width: 8pt; height: 8pt; border-radius: 4pt; background: #08264c; }
        .pin-tip { position: absolute; top: 14pt; left: 2pt; width: 0; height: 0; border: 8pt solid transparent; border-top: 11pt solid #f34737; }
        .photo { top: {{ $hiring['photo_top'] }}pt; left: 0; width: 810pt; height: {{ 922 - $hiring['photo_top'] }}pt; overflow: hidden; background: #092c50; }
        .photo img { position: absolute; top: 0; left: {{ $hiring['photo_top'] - 517 }}pt; width: {{ 2 * (922 - $hiring['photo_top']) }}pt; }
        .footer { top: {{ 922 + (90 - $hiring['application_line']['lineHeight'] - 16) / 2 }}pt; left: 44pt; width: 722pt; }
        .footer .pay-banner { padding: 6pt 10pt; }
        .apply div { white-space: nowrap; }
    </style>
</head>
<body>
    <main class="sheet">
        <header class="identity">
            @if ($logo)
                <img src="{{ $logo }}" alt="{{ $company }}">
            @else
                {{ $company }}
            @endif
        </header>
        <div class="slash" aria-hidden="true"></div>
        <div class="slash secondary" aria-hidden="true"></div>
        <div class="speed-line left" aria-hidden="true"></div>
        <div class="speed-line right" aria-hidden="true"></div>
        <p class="eyebrow">{{ $hiring['urgent'] ? 'URGENT HIRING' : 'WE’RE HIRING' }}</p>
        <div class="role" role="heading" aria-level="1">
            @foreach ($headline['lines'] as $line)
                <div>{{ $line }}</div>
            @endforeach
        </div>
        @if ($line = $hiring['compensation_line'])
            <div class="compensation">
                <div class="pay-banner">
                    <p class="pay" style="font-size: {{ $line['size'] }}pt; line-height: {{ $line['lineHeight'] }}pt;">{{ $line['lines'][0] }}</p>
                </div>
            </div>
        @endif
        <div class="location" style="font-size: {{ $hiring['location_lines']['size'] }}pt; line-height: {{ $hiring['location_lines']['lineHeight'] }}pt;">
            @foreach ($hiring['location_lines']['lines'] as $line)
                <div>
                    @if ($loop->first)
                        <span class="pin" aria-hidden="true"><span class="pin-head"></span><span class="pin-tip"></span><span class="pin-dot"></span></span>
                    @endif
                    {{ $line }}
                </div>
            @endforeach
        </div>
        <div class="photo">
            <img src="{{ $photo }}" alt="{{ $hiring['photo_alt'] }}">
        </div>
        <footer class="footer">
            <div class="pay-banner">
                <div class="apply" style="font-size: {{ $hiring['application_line']['size'] }}pt; line-height: {{ $hiring['application_line']['lineHeight'] }}pt;">
                    <div>{{ $hiring['application_line']['lines'][0] }}</div>
                </div>
            </div>
        </footer>
    </main>
</body>
</html>
