@include('errors.layout', [
  'code'     => 404,
  'title'    => 'That page does not exist',
  'fallback' => 'The address is wrong, or what it pointed at has since been deleted.',
  'advice'   => 'Check the link, or find the record from the dashboard.',
])
