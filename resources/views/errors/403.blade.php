@include('errors.layout', [
  'code'     => 403,
  'title'    => 'You do not have access to this',
  'fallback' => 'Your role does not allow this action, or the record belongs to a district you do not cover.',
  'advice'   => 'If you believe you should have access, ask the Inspection Unit to check your role.',
])
