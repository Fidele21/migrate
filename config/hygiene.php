<?php

/**
 * Hygiene inspection - the chapters of the City of Kigali hygiene
 * instructions, and the kinds of premises each one is used on.
 *
 * Source: Instructions No 01/09 of 15/09/2016 of the City of Kigali
 * Council Relating to Hygiene in the City of Kigali.
 *
 * One chapter is one inspection type. Within a chapter the instructions
 * give a separate list of questions for each kind of premises - a
 * restaurant is not judged by the questions asked of a prison - so each
 * kind carries its own checklist, held in the stage column the same way
 * construction holds substructure and superstructure and a desk review
 * holds its kind of application.
 *
 * A chapter whose instructions give one list has no kinds and one
 * checklist, published against a null stage.
 *
 * Every item in the source carries 1 mark, so a score here is the
 * proportion of the chapter's questions answered compliantly. The
 * instructions set no weights and none are invented.
 *
 * Chapter VIII (Hygiene Along the Roads and in Public Gardens) and
 * Section IX-2 (Public Protected Areas) are named in the source
 * workbook's own summary but ship no list of questions, so neither is
 * published here. Add the sheets to the workbook and they can be.
 */
return [

    'chapters' => [

        'hyg_waste' => [
            'name'    => 'Waste Treatment',
            'short'   => 'Waste Treatment',
            'chapter' => 'Chapter II: Waste Treatment',
            /* One list of questions, so one checklist and nothing to choose. */
            'kinds'   => [],
        ],

        'hyg_public_places' => [
            'name'    => 'Hygiene in Public Places',
            'short'   => 'Public Places',
            'chapter' => 'Chapter III: Hygiene in Public Places',
            'kinds'   => [
                'restaurants'       => 'Restaurants',
                'lodges'            => 'Lodges',
                'bars'              => 'Bars',
                'marketplace'       => 'Marketplace',
                'health_facilities' => 'Health Facilities',
                'hair_salons'       => 'Hair Salons',
                'schools'           => 'Schools',
                'bus_stations'      => 'Bus Stations',
                'prisons'           => 'Prisons',
                'public_lavatories' => 'Public Lavatories',
                'sauna'             => 'Sauna',
                'swimming_pools'    => 'Swimming Pools',
                'petrol_stations'   => 'Petrol Stations',
                'places_of_worship' => 'Places of Worship',
            ],
        ],

        'hyg_food_plant' => [
            'name'    => 'Hygiene in Food Processing Plants',
            'short'   => 'Food Processing',
            'chapter' => 'Chapter V: Hygiene in a Food Processing Plant',
            'kinds'   => [
                'bakery'              => 'Bakery',
                'butcher_fish_market' => 'Butcher Shop & Fish Market',
                'slaughterhouses'     => 'Slaughterhouses',
                'dairy_plant'         => 'Dairy Plant',
                'milk_sales'          => 'Milk Sales Centre',
                'grinding_mill'       => 'Grinding Mill Site',
            ],
        ],

        'hyg_industrial' => [
            'name'    => 'Hygiene in Factories, Workshops, Garages & Car Washes',
            'short'   => 'Factories & Garages',
            'chapter' => 'Chapter VI: Hygiene in Factories, Carpentry Workshop, Garages and Car Wash Sites',
            'kinds'   => [
                'factories'          => 'Factories',
                'carpentry_workshop' => 'Carpentry Workshop',
                'car_wash'           => 'Car Wash Sites',
                'garages'            => 'Garages',
            ],
        ],

        'hyg_buildings' => [
            'name'    => 'Hygiene in Various Buildings',
            'short'   => 'Various Buildings',
            'chapter' => 'Chapter VII: Hygiene in Various Buildings',
            'kinds'   => [
                'residential_houses'   => 'Residential Houses',
                'commercial_buildings' => 'Commercial Buildings',
            ],
        ],

        'hyg_protected_areas' => [
            'name'    => 'Hygiene in Protected Areas & Unconstructed Plots',
            'short'   => 'Protected Areas',
            'chapter' => 'Chapter IX: Hygiene in Protected Areas and Unconstructed Plots',
            'kinds'   => [
                'unconstructed_plots' => 'Unconstructed Plots & Unfinished Houses',
                'quarries'            => 'Quarries',
                'marshlands'          => 'Marshlands',
            ],
        ],

    ],

];
