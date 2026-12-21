<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The photograph credit on the sign-in page
    |--------------------------------------------------------------------------
    |
    | A city's own picture of itself usually belongs to somebody - the
    | photographer, a City department, a stock licence - and the place to
    | say so is under the picture. Set this and the line appears at the
    | foot of the sign-in page's image panel; leave it empty and no line
    | is drawn.
    |
    | It shows only when there is a photograph to credit. Until one is put
    | in public/images (see App\Services\Branding::cityscapes() for the
    | names and the folder it answers to), the page draws its own artwork
    | and this says nothing.
    |
    |   BRANDING_PHOTO_CREDIT="Photographs: City of Kigali"
    |
    */

    'photo_credit' => env('BRANDING_PHOTO_CREDIT'),

    /*
    |--------------------------------------------------------------------------
    | What the sign-in page says, while nobody has signed in yet
    |--------------------------------------------------------------------------
    |
    | The page turns slowly through these, one at a time, over the
    | photographs. They are about the work the system is for, because the
    | people reading them are the people who do it: an inspector at six in
    | the morning before a site visit, a secretary with forty letters to
    | serve. A line that says something true about that work is worth more
    | to them than a line about software.
    |
    | Edit, reorder or cut these freely - the page shows however many are
    | here, and hides the whole block if the list is empty. Keep them short
    | enough to read at a glance and written as statements, not slogans.
    |
    | 'line' is what is shown large. 'note' is the quieter half-sentence
    | under it, and may be left out.
    |
    */

    'quotes' => [
        [
            'line' => 'What is written down can be answered for.',
            'note' => 'Every inspection, report and letter on this platform carries the name of whoever stood behind it.',
        ],
        [
            'line' => 'A record outlasts the visit.',
            'note' => 'The findings of a morning on site are still the findings five years on, when somebody asks.',
        ],
        [
            'line' => 'One register, read the same way by every office.',
            'note' => 'The Unit, the districts and the One Stop Center work from one record of the city, not four.',
        ],
        [
            'line' => 'A safer city is built one premises at a time.',
            'note' => 'Each visit recorded here is a building that was checked on behalf of the people inside it.',
        ],
        [
            'line' => 'Enforcement is only fair when it is documented.',
            'note' => 'A fine stands on the letter that served it, and the letter stands on the inspection behind it.',
        ],
    ],

];
