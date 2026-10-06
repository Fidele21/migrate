{{--
  The letter as a Word document.

  There is no second rendering here. The body comes from
  partials/letter-document, which is also what the letter page shows, what
  the print view prints, and what a reviewer approves - so the file that
  opens in Word is the document that was read on screen.

  This file supplies only what a standalone document needs and a Blade
  layout would otherwise have given it: the page geometry, the fonts, and
  the word-processor hints. Word reads it as HTML.

  Used where the inspection type has no approved .docx yet. Where one
  exists, LetterController sends the officer to that file instead - the
  City's own stationery, filled from these same values.
--}}
<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:w="urn:schemas-microsoft-com:office:word">
<head>
  <meta charset="UTF-8">
  <meta name="ProgId" content="Word.Document">
  <title>{{ $body['letter_name'] }} — {{ $letter->title }}</title>

  {{-- Word's own page setup. The @page rule is what Word reads for
       margins; CSS on body is ignored for geometry. --}}
  <!--[if gte mso 9]><xml>
    <w:WordDocument>
      <w:View>Print</w:View>
      <w:Zoom>100</w:Zoom>
      <w:DoNotOptimizeForBrowser/>
    </w:WordDocument>
  </xml><![endif]-->

  {{-- One number, from config/letters.php, so this file and the filled
       .docx cannot drift to different sizes. --}}
  @php $pt = config('letters.word.font_size', 10.5); @endphp

  <style>
    @page {
      size: 21cm 29.7cm;
      margin: 2cm 2cm 2.5cm 2cm;
      mso-page-orientation: portrait;
    }

    body {
      font-family: 'Montserrat', Arial, sans-serif;
      font-size: {{ $pt }}pt;
      line-height: 1.6;
      color: #000;
      margin: 0;
    }

    p, div, td, li, span {
      font-family: 'Montserrat', Arial, sans-serif;
      font-size: {{ $pt }}pt;
    }

    .letterhead { margin: 0 0 14pt; }
    .letterhead img { display: block; width: 100%; height: auto; }

    .l-body { text-align: justify; }
    .sig-img { height: 52pt; display: block; margin-bottom: 4pt; }
    .l-footer {
      border-top: 1pt solid #E0E0E0;
      margin-top: 24pt;
      padding-top: 6pt;
      font-size: 7.5pt;
      color: #00B0F0;
      text-align: center;
    }
    /* The inspector's list is set left, not justified: stretching three
       words of a numbered line across the page to meet a right margin
       that is not there reads as a mistake. The filled .docx sets the
       same paragraph left for the same reason - see LetterDocx::layout. */
    .l-reqs .l-req { margin-bottom: 5pt; text-align: left; }

    /* Each .page is a sheet: the second one starts a new page in Word. */
    .page + .page { page-break-before: always; }
  </style>
</head>
<body>

@include('partials.letter-document', ['body' => $body, 'forWord' => true])

</body>
</html>
