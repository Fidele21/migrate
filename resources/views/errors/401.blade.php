@include('errors.layout', [
  'code'     => 401,
  'title'    => 'Please sign in',
  'fallback' => 'You are not signed in, or your session has ended.',
  'advice'   => 'Sign in again and try what you were doing once more.',
])
