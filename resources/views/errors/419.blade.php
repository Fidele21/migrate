@include('errors.layout', [
  'code'     => 419,
  'title'    => 'The page expired',
  'fallback' => 'You were on that page a long time, or the file you sent was larger than the server accepts.',
  'advice'   => 'Go back, reload the page and try again. If you were uploading, use a smaller file.',
])
