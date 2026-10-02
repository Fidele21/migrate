@include('errors.layout', [
  'code'     => 503,
  'title'    => 'The platform is down for maintenance',
  'fallback' => 'It is being updated and will be back shortly.',
  'advice'   => 'Try again in a few minutes.',
])
