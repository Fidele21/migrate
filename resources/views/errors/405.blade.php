@include('errors.layout', [
  'code'     => 405,
  'title'    => 'That is not how this page works',
  'fallback' => 'The action was sent in a way this page does not accept.',
  'advice'   => 'Go back and use the buttons on the page rather than a saved address.',
])
