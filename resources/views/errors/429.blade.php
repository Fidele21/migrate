@include('errors.layout', [
  'code'     => 429,
  'title'    => 'Too many attempts',
  'fallback' => 'This came too often in a short time, so the platform has paused it.',
  'advice'   => 'Wait a minute and try again.',
])
