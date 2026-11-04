<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$t = DB::table('checklist_templates')->where('type_code','building')->orderByDesc('version')->first();
$labels = DB::table('checklist_items as ci')->join('checklist_sections as cs','cs.id','=','ci.section_id')
  ->where('cs.template_id',$t->id)->orderBy('ci.id')->pluck('ci.label');

foreach ($labels as $i => $l) {
    printf("%2d. %s\n    MET  %s\n    TODO %s\n", $i + 1, $l,
        App\Support\Finding::met($l), App\Support\Finding::pending($l));
}
