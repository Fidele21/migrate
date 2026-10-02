@include('errors.layout', [
  'code'     => 500,
  'title'    => 'Something went wrong at our end',
  'fallback' => 'The platform could not complete what you asked. Nothing you did caused it.',
  'advice'   => 'Try again. If it happens a second time, report it rather than repeating it.',
])
