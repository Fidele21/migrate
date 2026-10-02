@include('errors.layout', [
  'code'     => 422,
  'title'    => 'That could not be accepted',
  'fallback' => 'Something in what was sent does not satisfy a rule the platform enforces.',
  'advice'   => 'Correct it and try again.',
])
