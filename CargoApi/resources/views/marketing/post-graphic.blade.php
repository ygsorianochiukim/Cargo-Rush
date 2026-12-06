<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 0; }
        body { margin: 0; font-family: "{{ $bodyFont }}", "DejaVu Sans", sans-serif; }
        .sheet { position: relative; width: 810pt; height: 810pt; overflow: hidden; background: #07182e; color: #fff; }
        .photo, .scrim, .identity, .topic, .headline, .cta, .accent, .diagonal { position: absolute; }
        .photo { width: 810pt; left: 0; display: block; }
        .identity { top: 36pt; left: 52pt; }
        .logo { display: inline-block; padding: 6pt 12pt; }
        .logo img { max-width: 170pt; max-height: 43pt; vertical-align: middle; }
        .brand { margin: 0; font-size: 24pt; font-weight: bold; }
        .topic { margin: 0; font-size: 15pt; font-weight: bold; line-height: 1.18; }
        .headline { margin: 0; font-family: "{{ $headlineFont }}", sans-serif; font-size: {{ $size }}pt; line-height: 1.03; font-weight: bold; font-style: {{ $headlineFont === 'Archivo' ? 'normal' : 'italic' }}; }
        .headline div { white-space: nowrap; }
        .headline .emphasis { color: #ff6258; }
        .cta { margin: 0; font-size: 20pt; font-weight: bold; line-height: 1.2; background: #085bad; }
        .accent { height: 8pt; background: #ed4b41; }
        .diagonal { transform: skewX(-23deg); }

        .hero .photo { top: 218pt; }
        .hero .scrim { top: 0; left: 0; width: 810pt; height: 331pt; background: #07182e; opacity: .92; }
        .hero .identity { left: 55pt; top: 32pt; }
        .hero .topic { top: 101pt; left: 57pt; width: 690pt; color: #85caff; }
        .hero .headline { top: 135pt; left: 55pt; width: 700pt; }
        .hero .accent { top: 327pt; left: 0; width: 115pt; }
        .hero .cta { bottom: 36pt; left: 56pt; width: 575pt; padding: 16pt 20pt; }
        .hero .diagonal { bottom: -24pt; right: 14pt; width: 90pt; height: 114pt; background: #ed4b41; }

        .dispatch .photo { top: 0; left: -138pt; width: auto; height: 810pt; }
        .dispatch.highway .photo { left: 110pt; }
        .dispatch.provincial .photo { left: 215pt; }
        .dispatch.depot .photo { left: -385pt; }
        .dispatch .scrim { top: 0; left: 0; width: 378pt; height: 810pt; background: #eef5fc; }
        .dispatch .identity { left: 35pt; top: 43pt; }
        .dispatch .brand { color: #07182e; font-size: 21pt; width: 278pt; }
        .dispatch .logo { padding: 5pt 9pt; }
        .dispatch .topic { top: 144pt; left: 43pt; width: 281pt; color: #165b99; }
        .dispatch .headline { top: 203pt; left: 39pt; width: 302pt; color: #07182e; }
        .dispatch .headline .emphasis { color: #ae2924; }
        .dispatch .accent { top: 122pt; left: 42pt; width: 62pt; }
        .dispatch .cta { bottom: 43pt; left: 39pt; width: 250pt; padding: 15pt 18pt; font-size: 16pt; }
        .dispatch .diagonal { top: -10pt; left: 346pt; width: 16pt; height: 830pt; background: #1980d9; transform: skewX(-4deg); }

        .route { background: #0b3872; }
        .route .photo { top: 0; }
        .route .scrim { top: 456pt; left: 0; width: 810pt; height: 354pt; background: #0b3872; opacity: .97; }
        .route .identity { top: 34pt; left: 48pt; }
        .route .brand { padding: 8pt 12pt; background: #07182e; }
        .route .topic { top: 472pt; left: 58pt; width: 676pt; color: #a8d7ff; }
        .route .headline { top: 517pt; left: 54pt; width: 695pt; }
        .route .accent { top: 453pt; left: 0; width: 810pt; height: 4pt; background: #46a6fd; }
        .route .cta { bottom: 27pt; left: 57pt; width: 646pt; padding: 9pt 14pt; background: #ad2c28; font-size: 17pt; }
        .route .diagonal { top: 404pt; right: 42pt; width: 58pt; height: 52pt; background: #ee4d43; }

        .with-contact.hero .cta { bottom: 109pt; }
        .with-contact.dispatch .cta { bottom: 110pt; }
        .with-contact.route .topic { top: 470pt; }
        .with-contact.route .headline { top: 501pt; }
        .with-contact.route .cta { bottom: 103pt; font-size: 16pt; }
        .contact {
            position: absolute; bottom: 0; left: 0; width: 696pt;
            padding: 9pt 57pt 11pt; background: #07182e; color: #fff;
            border-top: 4pt solid #46a6fd; font-size: 14pt; line-height: 1.35;
        }
        .contact p { margin: 0; }
        .contact .website { color: #a8d7ff; font-size: 16pt; font-weight: bold; }

        .cargorush { background: #103F70; }
        .cargorush .logo { padding: 6pt 12pt; background: #DFF0FF; }
        .cargorush .logo img { width: 230pt; max-width: none; max-height: none; }
        .cargorush.hero .headline { top: 126pt; }
        .cargorush.hero .scrim, .cargorush.route .scrim, .cargorush .contact { background: #103F70; }
        .cargorush.dispatch .scrim { background: #DFF0FF; }
        .cargorush.dispatch .headline { color: #1F1F1F; }
        .cargorush.dispatch .headline .emphasis { color: #A11807; }
        .cargorush .headline .emphasis { color: #FF8F7A; }
        .cargorush .topic, .cargorush .contact .website { color: #8FD0FF; }
        .cargorush.dispatch .topic { color: #15589C; }
        .cargorush .cta, .cargorush .diagonal { background: #A11807; }
        .cargorush.dispatch .diagonal, .cargorush .accent { background: #15589C; }
        .cargorush .contact { border-color: #2B7AC9; }
    </style>
</head>
<body>
    <main @class(['sheet', $layout, $scene, 'with-contact' => $contact !== null, 'cargorush' => $cargoRush])>
        <img class="photo" src="{{ $photo }}" alt="{{ $truck ? 'Truck with the CargoRush Trucking Services logo on its trailer' : '' }}"
            @if ($truck) style="left: {{ $truck['photo_left'] }}pt; width: {{ $truck['photo_width'] }}pt; height: auto;" @endif>
        <div class="scrim"></div>
        <div class="diagonal"></div>
        <div class="accent"></div>
        <header class="identity">
            @if ($logo)
                <div class="logo"><img src="{{ $logo }}" alt="{{ $company }}"></div>
            @else
                <p class="brand">{{ $company }}</p>
            @endif
        </header>
        <p class="topic">{{ $topic }}</p>
        <div class="headline" role="heading" aria-level="1">
            @foreach ($lines as $line)
                <div @class(['emphasis' => $loop->last && ! $loop->first])>{{ $line }}</div>
            @endforeach
        </div>
        <p class="cta">{{ $cta }}</p>
        @if ($contact)
            <footer class="contact">
                <p>{{ $contact['email'] }} &nbsp;·&nbsp; {{ $contact['mobile'] }}</p>
                <p>{{ $contact['address'] }}</p>
                <p class="website">{{ $contact['website'] }}</p>
            </footer>
        @endif
    </main>
</body>
</html>
