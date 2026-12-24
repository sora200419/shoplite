{{--
    The API docs page (config/scramble.php). The viewer, Stoplight Elements, comes from a CDN, so
    the page needs internet access; /docs/api.json does not. The integrity hashes make the browser
    refuse a changed file. They were computed from the files on unpkg, which are byte for byte those
    of the npm package @stoplight/elements 8.4.2. To upgrade, change the version and both hashes:
    openssl dgst -sha384 -binary FILE | base64 -w0
--}}
<!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $config->get('ui.title') }}</title>
    {{-- Not `defer`: the element must exist before the script below hands it the document. --}}
    <script src="https://unpkg.com/@stoplight/elements@8.4.2/web-components.min.js"
        integrity="sha384-JQMvMNVvV8QXHXbrUyttKUojmPo2SI/3ztEsfv2seW/Gdqh8uvfVZSc/8rpCSYP4"
        crossorigin="anonymous"></script>
    <link rel="stylesheet" href="https://unpkg.com/@stoplight/elements@8.4.2/styles.min.css"
        integrity="sha384-4SEI8azIKLxyKQW9QIuPrsJaVzrXaKHhlf82/u3KR1Cw5T9lYqsgzg+4MWygH2N2"
        crossorigin="anonymous">
    <style>
        html, body { margin: 0; height: 100%; }
    </style>
</head>
<body>
<elements-api id="docs"
    @foreach ($config->renderer()->all(except: ['theme', 'tryItCredentialsPolicy']) as $name => $value)
        @continue(! $value)
        {{ $name }}="{{ $value === true ? 'true' : $value }}"
    @endforeach
></elements-api>
<noscript>This page needs JavaScript. The document itself is at <a href="/docs/api.json">/docs/api.json</a>.</noscript>
<script>
    document.getElementById('docs').apiDescriptionDocument = @json($spec);
</script>
</body>
</html>
