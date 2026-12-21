<?php

/**
 * Enforcement correspondence — City of Kigali Inspection Unit.
 *
 * Letters follow the format used by the unit: a reference line, the
 * addressee, a subject, a sequence of paragraphs each opening with
 * "Dushingiye ku…" citing the authority relied upon, the decision
 * itself, the consequence of non-compliance, and the distribution list.
 *
 * Letters are issued in Kinyarwanda. The wording below is taken from
 * the unit's own correspondence and must be reviewed by the Chief
 * Inspector before any change is published.
 */
return [

    /* ----------------------------------------------------------
       Reference numbering
       Example: 8210/07.01.14/26
       ---------------------------------------------------------- */
    'reference' => [
        'registry_code' => '07.01.14',
        'format'        => ':serial/:registry/:year',
        'start_serial'  => 8211,
    ],

    /* ----------------------------------------------------------
       Legal authority

       The citation the letter opens with, by inspection type. A letter
       about a petrol station cites the RURA regulation; one about an
       occupied building does not. 'default' is used where a type has no
       citation of its own, and is deliberately the general building
       instruction rather than silence.
       ---------------------------------------------------------- */
    'authority' => [

        /* Ongoing construction cites the instrument plainly, without the
           appendix and paragraph an occupied-building letter names. Taken
           from the unit's Ongoing.docx. */
        'construction' => "iteka rya Minisitiri N° 03/CAB.M/019 ryo ku wa 15/04/2019 "
            . "rishyiraho amabwiriza ajyanye n’imitunganyirize y’imijyi n’imyubakire",

        /* Used where an inspection type has no citation of its own. The
           general building instruction rather than silence: a letter that
           cites nothing has no authority behind it. */
        'default' => 'Iteka rya Minisitiri No 03/Cab.M/019 ryo ku wa 15/04/2019 '
            . "rishyiraho amabwiriza ajyanye n'imitunganyirize y'imijyi n'imyubakire",

        'building' => 'Iteka rya Minisitiri No 03/Cab.M/019 ryo ku wa 15/04/2019 '
            . "rishyiraho amabwiriza ajyanye n'imitunganyirize y'imijyi n'imyubakire "
            . 'mu mugereka wa II urebana n\'amabwiriza y\'imyubakire mu gika cyawo cya 14, '
            . 'aho inyubako zikoreshwa zigomba gukorerwa ubugenzuzi mu rwego rwo kugenzura '
            . "umutekano w'inyubako n'uw'abazikoresha no kugenzura uburyo buhari bwo "
            . "gukumira inkongi z'umuriro",

        /* Updated to the wording the unit uses, which cites the
           section as well as the paragraph and adds the RURA regulation. */
        'petrol' => 'Iteka rya Minisitiri No 03/Cab.M/019 ryo ku wa 15/04/2019 '
            . "rishyiraho amabwiriza ajyanye n'imitunganyirize y'imijyi n'imyubakire "
            . "mu mugereka wa II urebana n'amabwiriza y'imyubakire, igice cya 5 "
            . 'mu gika cyawo cya 14, aho ibigo bicuruza lisansi bigomba gukorerwa '
            . "ubugenzuzi mu rwego rwo kugenzura umutekano w'ikigo n'uw'abagikoresha "
            . "no kugenzura uburyo buhari bwo gukumira inkongi z'umuriro; "
            . 'Dushingiye ku mabwiriza agenga sitasiyo za lisanse mu Rwanda '
            . 'no: 010/energy/rura/2025 yo ku wa 12/08/2025',
    ],

    /* ----------------------------------------------------------
       Letter types
       ---------------------------------------------------------- */
    /* ----------------------------------------------------------
       Letter types
       Each carries its own approved .docx — a closure letter and an
       enforcement notice are different documents with different
       required paragraphs, not one document with parts hidden or shown.
       'template' is null where no approved file exists yet: the letter
       type can be defined and selected, but cannot be downloaded until
       the file is provided and placed in storage/app/templates/.
       ---------------------------------------------------------- */
    /* ----------------------------------------------------------
       Letter types
       'template' — the approved .docx that download() fills. Null
       where no file has been provided yet; download refuses cleanly.
       'requires' — the clause that makes this the kind of letter it is.
       Dropped for want of a fact, the letter is incomplete: the approved
       .docx cannot leave a paragraph out, so it would print the gap the
       screen avoided and the printed letter would stop matching the one
       that was read and approved. Export refuses instead.
       'body' — the sequence of clauses (keys into 'clauses' below)
       used only to assemble the starting text shown in the editor on
       first open. Editing afterward is free text — this list only
       decides what the letter begins as.
       ---------------------------------------------------------- */
    'types' => [

        /* Never offered on the type picker (see LetterController::formData,
           which excludes it) and never assembled from clauses - there is no
           fixed legal wording for an appeal response, only the Director's
           own case-specific reply. Reaching here through the same
           draft/edit/review/export/import screens as every other letter is
           the whole point of AppealResponseController; this entry is what
           makes that legal - 'appeal_response' would otherwise fail
           LetterController::validated()'s own 'in:' check on letter_type. */
        'appeal_response' => [
            'name'     => 'Appeal Response',
            'name_rw'  => 'Igisubizo ku bujurire',
            'subject'  => 'Igisubizo ku bujurire bwanyu',
            'deadline' => 0,
            'template' => null,
            /* A key nothing in 'clauses' defines, so fromClauses() resolves
               it to nothing rather than falling through to the enforcement
               notice's own wording - the one fallback that must never
               reach an appeal response, which the officer always writes
               themselves. See LetterText::fromClauses(). */
            'body'     => ['appeal_response_has_no_standard_clauses'],
        ],

        'enforcement' => [
            'name'     => 'Enforcement Notice',
            'requires' => ['requirements'],
            'name_rw'  => 'Ibaruwa y\'ubugenzuzi',
            'subject'  => 'Ubugenzuzi bwakorewe inyubako yanyu',
            'deadline' => 30,
            'template' => 'letter_no_fine.docx',
            'body'     => ['authority', 'inspection', 'requirements', 'deadline', 'thanks'],
        ],

        'fine' => [
            'name'     => 'Notice of Fine',
            'requires' => ['fine'],
            'name_rw'  => 'Ibaruwa y\'ihazabu',
            'subject'  => 'Ubugenzuzi bwakorewe inyubako yanyu',
            'deadline' => 30,
            'template' => 'letter_fine.docx',
            'body'     => ['authority', 'inspection', 'fine', 'thanks'],
        ],

        'extension' => [
            'name'     => 'Extension of Deadline',
            'requires' => ['extension'],
            'name_rw'  => 'Gusubiza ibaruwa',
            'subject'  => 'Gusubiza ibaruwa yanyu',
            'deadline' => 30,
            'template' => null, // not yet provided
            'body'     => ['authority', 'inspection', 'prior_correspondence', 'extension', 'thanks'],
        ],

        'closure_permanent' => [
            'name'     => 'Notice of Closure (Permanent)',
            'requires' => ['closure'],
            'name_rw'  => 'Ibaruwa yo guhagarika ibikorwa burundu',
            'subject'  => 'Guhagarika burundu ibikorwa by\'ikigo cyanyu',
            'deadline' => 0,
            'template' => 'letter_closure_permanent.docx',
            'body'     => ['authority', 'inspection', 'prior_correspondence', 'closure'],
        ],

        'closure_temporary' => [
            'name'     => 'Notice of Closure (Temporary)',
            'requires' => ['closure_temporary'],
            'name_rw'  => 'Ibaruwa yo guhagarika ibikorwa by\'agateganyo',
            'subject'  => 'Guhagarika by\'agateganyo ibikorwa by\'ikigo cyanyu',
            'deadline' => 0,
            'template' => 'letter_closure_temporary.docx',
            'body'     => ['authority', 'inspection', 'prior_correspondence', 'closure_temporary'],
        ],

        'clearance' => [
            'name'     => 'Certificate of Compliance',
            'requires' => ['clearance'],
            'name_rw'  => 'Icyemezo cyo kubahiriza ibisabwa',
            'subject'  => 'Kubahiriza ibisabwa nyuma y\'ubugenzuzi',
            'deadline' => 0,
            'template' => null, // not yet provided
            'body'     => ['authority', 'inspection', 'clearance', 'thanks'],
        ],

        /* The drafter writes this one directly - LetterText::sourceOf()
           treats a filled letter_body as STORED and reads it ahead of
           any clause assembly, so no 'body'/'requires' sequence is
           needed here the way the clause-driven types above need one.
           Kept out of the ordinary "Draft Letter" dropdown by
           LetterController::formData() - it may only be created from
           an open FineAppeal. */
        'appeal_response' => [
            'name'     => 'Response to Appeal',
            'name_rw'  => 'Igisubizo ku bujurire',
            'deadline' => 0,
            'template' => null,
        ],
    ],

    /* ----------------------------------------------------------
       Standard paragraphs. Placeholders are replaced at generation.
       ---------------------------------------------------------- */
    'clauses' => [

        'authority' => 'Dushingiye ku :authority;',

        /* The full citation, spelled out, for the letters whose approved
           form prints it in one paragraph rather than by reference. */
        'legal_basis' => "Dushingiye ku Iteka rya Minisitiri No 03/Cab.M/019 ryo ku wa 15/04/2019 rishyiraho amabwiriza ajyanye n'imitunganyirize y'imijyi n'imyubakire mu mugereka wa II urebana n'amabwiriza y'imyubakire, igice cya 5 mu gika cyawo cya 14, aho ibigo bicuruza lisansi bigomba gukorerwa ubugenzuzi mu rwego rwo kugenzura umutekano w'ikigo n'uw'abagikoresha no kugenzura uburyo buhari bwo gukumira inkongi z'umuriro; Dushingiye ku mabwiriza agenga sitasiyo za lisanse mu Rwanda no: 010/energy/rura/2025 yo ku wa 12/08/2025;",

        /* The general wording. Inspection types whose findings read
           differently override this in 'clause_overrides' below - a
           wastewater inspection does not report missing extinguishers. */
        'inspection' => 'Dushingiye ku bugenzuzi bwakozwe ku wa :inspection_date '
            . 'mu kigo cyanyu (:premises) giherereye mu murenge wa :sector '
            . 'mu kibanza gifite UPI: :upi, hakagaragara ko bimwe mu bisabwa '
            . "n'amategeko bitubahirijwe;",

        'requirements' => 'Tubandikiye tubasaba gukosora ibitagenda byose byagaragajwe '
            . 'mu bugenzuzi, mu gihe cy\'iminsi :deadline (:deadline days) '
            . 'uhereye ku munsi wakiriyeho iyi baruwa;',

        'prior_correspondence' => 'Dushingiye ku ibaruwa mwandikiwe ifite Ref No: :prior_ref '
            . 'yo ku wa :prior_date, dushingiye kandi ku ibaruwa yanyu mwatwandikiye '
            . 'yo ku wa :reply_date musaba kongererwa igihe cyo gushyira mu bikorwa '
            . 'ibyo mwasabwe mu ibaruwa yavuzwe haruguru;',

        'extension' => 'Tubandikiye tubamenyesha ko mwongerewe indi minsi :deadline '
            . '(:deadline days) yo kubahiriza ibyo mwasabwe byose nkuko bikubiye '
            . 'mu ibaruwa mwandikiwe ifite Ref No: :prior_ref yo ku wa :prior_date '
            . 'mutabyubahiriza mukazahanwa hakurikijwe Iteka ryavuzwe haruguru;',

        'deadline' => 'Mutabyubahiriza mu gihe cyatanzwe, mukazahanwa hakurikijwe '
            . 'Iteka ryavuzwe haruguru;',

        'closure' => 'Tubandikiye tubamenyesha ko ibikorwa by\'ikigo bihagaritswe '
            . 'kugeza igihe ibyasabwe byose bizaba byubahirijwe, hakurikijwe '
            . 'Iteka ryavuzwe haruguru;',
      
        'closure_temporary' => "Tubandikiye tubamenyesha ko ibikorwa by'ikigo bihagaritswe by'agateganyo, "
            . "kugeza igihe ibisabwa byose bizaba byubahirijwe. Ibikorwa bizasubukurwa "
            . "gusa nyuma y'ubugenzuzi bwo kwemeza ko ibisabwa byose byujujwe, "
            . "hakurikijwe amategeko.",

        'fine' => "Tubandikiye tubamenyesha ko, hakurikijwe ibyagaragajwe mu bugenzuzi, "
            . "mwahawe ihazabu ry'amafaranga y'u Rwanda :fine_amount (RWF), "
            . "hashingiwe kuri :fine_legal_basis. Iri hazabu rigomba kwishyurwa "
            . "bitarenze ku wa :fine_due_date, mutabikora mukazahanwa hakurikijwe "
            . "amategeko.",

        'clearance' => 'Tubandikiye tubamenyesha ko nyuma y\'ubugenzuzi bwakozwe, '
            . 'byagaragaye ko ibyasabwe byose byubahirijwe;',

        'thanks' => "Tuboneyeho kubashimira uruhare runini mudahwema kutugaragariza "
            . "mu iterambere ry'Umujyi wa Kigali;",

        /* ----------------------------------------------------------
           The ongoing-construction fine letter.

           Transcribed from the unit's own Ongoing.docx, sentence for
           sentence. The wording is theirs and is not to be reworded here:
           it is what a court would read. Its placeholders were written as
           {plain} braces rather than ${marker} ones, so the file fills
           nothing through a TemplateProcessor - which is why the letter is
           rendered from these clauses instead, and why what is read on
           screen is exactly what prints.
           ---------------------------------------------------------- */

        'permit_and_report' => "Dushingiye kuruhushya rwo kubaka nimero: :permit_number "
            . "rwo ku wa :permit_date na raporo y’ubugenzuzi bwo ku wa :inspection_date "
            . "bwakozwe ku nyubako yanyu mwubaka mu kibanza gifite UPI: :upi "
            . "giherereye mu Karere ka :district, Umurenge wa :sector, "
            . "Akagari ka :cell Umudugudu :village igaragaza ko mwubaka mukora amakosa.",

        'faults_found' => "Turabamenyesha ko mwakoze amakosa nomero: :faults, "
            . "ahanishwa ibihano biteganywa n’umugereka wa IV w’Iteka rya Minisitiri "
            . "n° 03/cab.m/019 ryo ku wa 15/04/2019 rishyiraho amabwiriza ajyanye "
            . "n’imitunganyirize y’imijyi n’imyubakire, hakurikijwe ibyiciro "
            . "by’inyubako zakozweho amakosa;",

        'required_actions' => 'Bityo murasabwa ibi bikurikira:',

        'fine_payment' => "Kwishyura amande angana n’amafaranga y’u Rwanda ibihumbi "
            . "(:fine_amount Frw) mubanje kuyamenyekanisha munyuze ku rubuga "
            . "https://localgov.rra.gov.rw/ mu gihe kitarenze iminsi irindwi (7) "
            . "uhereye igihe muboneye uru rwandiko;",
    ],

    /* ----------------------------------------------------------
       The response to an appeal, by what the Director found.

       Not clauses, and not reached through 'bodies': an appeal response
       is assembled once, when the Director starts it, and stored as that
       letter's own body - which they then edit, export to Word, and
       import back like any other. See AppealResponseController.

       Three forms, because an appeal allowed, allowed in part, and
       refused are three different letters to receive. Which one is used
       follows from the outcome the Director recorded, never from the
       arithmetic: a fine that was correct all along is still an appeal
       that was answered.

       :revision is the one sentence the platform computes - what the
       figure or the decision actually became - because it must agree
       with what applyOutcome() will write and cannot be left to be
       retyped. Every other marker is an ordinary letter fact and
       resolves at render like the rest.

       The opening paragraph carries the unit's own note that this
       standard wording has not yet been approved by the Chief Inspector.
       It is stripped from what prints and raised as a caution on the
       drafting and review screens (see LetterText::PENDING). Delete the
       bracket once the unit has settled the Kinyarwanda - that deletion
       is the approval.
       ---------------------------------------------------------- */
    'appeal_bodies' => [

        'upheld' => [
            "[UMWANDIKO NTIWEMEJWE] Twakiriye ubujurire bwanyu bwo ku wa :appeal_date "
                . "bujyanye n'ihazabu ryabahawe hashingiwe ku bugenzuzi bwakorewe "
                . "ikigo cyanyu (:premises) giherereye mu kibanza gifite UPI: :upi, "
                . "bwakozwe ku wa :inspection_date;",

            "Dushingiye ku mpamvu mwatanze no ku bimenyetso byaherekeje ubujurire "
                . "bwanyu, twongeye gusuzuma ibyagaragajwe mu bugenzuzi;",

            "Tubamenyesha ko ubujurire bwanyu bwemewe. :revision",

            "Ibisabwa bisigaye byose bikomeza kubahirizwa nkuko bikubiye mu ibaruwa "
                . "mwandikiwe;",

            "Tuboneyeho kubashimira uruhare runini mudahwema kutugaragariza "
                . "mu iterambere ry'Umujyi wa Kigali;",
        ],

        'partly_upheld' => [
            "[UMWANDIKO NTIWEMEJWE] Twakiriye ubujurire bwanyu bwo ku wa :appeal_date "
                . "bujyanye n'ihazabu ryabahawe hashingiwe ku bugenzuzi bwakorewe "
                . "ikigo cyanyu (:premises) giherereye mu kibanza gifite UPI: :upi, "
                . "bwakozwe ku wa :inspection_date;",

            "Dushingiye ku mpamvu mwatanze no ku bimenyetso byaherekeje ubujurire "
                . "bwanyu, twongeye gusuzuma ibyagaragajwe mu bugenzuzi;",

            "Tubamenyesha ko ubujurire bwanyu bwemewe igice. :revision",

            "Ibisabwa bisigaye byose bikomeza kubahirizwa nkuko bikubiye mu ibaruwa "
                . "mwandikiwe;",

            "Tuboneyeho kubashimira uruhare runini mudahwema kutugaragariza "
                . "mu iterambere ry'Umujyi wa Kigali;",
        ],

        'rejected' => [
            "[UMWANDIKO NTIWEMEJWE] Twakiriye ubujurire bwanyu bwo ku wa :appeal_date "
                . "bujyanye n'ihazabu ryabahawe hashingiwe ku bugenzuzi bwakorewe "
                . "ikigo cyanyu (:premises) giherereye mu kibanza gifite UPI: :upi, "
                . "bwakozwe ku wa :inspection_date;",

            "Dushingiye ku mpamvu mwatanze no ku bimenyetso byaherekeje ubujurire "
                . "bwanyu, twongeye gusuzuma ibyagaragajwe mu bugenzuzi;",

            "Tubamenyesha ko ubujurire bwanyu butemewe, kandi ko ibyagaragajwe "
                . "mu bugenzuzi bikomeza kuba uko byanditswe. :revision",

            "Ibisabwa byose bikomeza kubahirizwa nkuko bikubiye mu ibaruwa "
                . "mwandikiwe;",

            "Tuboneyeho kubashimira uruhare runini mudahwema kutugaragariza "
                . "mu iterambere ry'Umujyi wa Kigali;",
        ],
    ],

    /* ----------------------------------------------------------
       The body a letter takes for a particular inspection type.

       A letter type declares a default sequence under 'types'; an entry
       here replaces it. The fine letter for ongoing construction is a
       different document from the fine letter for an occupied building -
       it cites the building permit, names every fault found, and asks for
       payment within seven days through the RRA portal - so it is given
       its own sequence rather than the general one with pieces bolted on.

       'recommendations' is not a sentence but the inspector's own list,
       set out where the unit's template puts it: in the body, not an
       annex.
       ---------------------------------------------------------- */
    'bodies' => [

        'construction' => [
            'fine' => [
                'authority',
                'permit_and_report',
                'faults_found',
                'required_actions',
                'fine_payment',
                'recommendations',
            ],
        ],
    ],

    /* ----------------------------------------------------------
       The clause a letter cannot do without, where the body differs.

       'requires' under 'types' names the clause for the general letter;
       an entry here replaces it for an inspection type with a body of its
       own. The ongoing-construction fine letter is not a fine letter
       without the paragraph naming the faults and the one asking for
       payment, and neither is the clause the general letter uses.
       ---------------------------------------------------------- */
    'requires_overrides' => [

        'construction' => [
            'fine' => ['faults_found', 'fine_payment'],
        ],
    ],

    /* ----------------------------------------------------------
       Letters the platform sets out itself, rather than filling an
       approved .docx.

       The unit's Ongoing.docx carries the wording but not the markers a
       TemplateProcessor fills - its placeholders are {plain} braces - so
       filling it would serve a letter reading "{Owner}". The wording is
       transcribed into the clauses above and rendered, which also means
       the letter on screen and the letter that prints are the same
       assembly rather than two that have to be kept in step.
       ---------------------------------------------------------- */
    'rendered' => [
        /* Empty.

           The ongoing-construction fine notice was the only entry, standing
           in for a file that could not then be filled. It can be filled
           now, and the unit has asked for it to be used, so the letter
           comes from the file and there is no second copy of it competing
           to be the letter.

           Nothing else belongs here. A letter type with no approved form is
           pending and says so; writing one from the general clauses, which
           are a fire-safety enforcement notice, is worse than saying there
           is not one yet. */
    ],

    /* ----------------------------------------------------------
       Who is copied, where an inspection type's letter differs.

       Ongoing construction copies the One Stop Centre and the Director
       General for economic development, and does not copy the Inspectorate.
       ---------------------------------------------------------- */
    'distribution_overrides' => [

        'construction' => [
            "Bwana Umuyobozi w'Umujyi wa Kigali;",
            "Bwana/Madamu Umuyobozi w'Umujyi wa Kigali Wungirije (Bombi);",
            "Madamu Umuyobozi Mukuru w'Ibikorwa by'Umujyi wa Kigali;",
            "Bwana Umuyobozi Nshingwabikorwa w'Akarere ka :district;",
            "Bwana Umuyobozi mukuru ushinzwe iterambere n'ubukungu, Umujyi wa Kigali;",
            "Bwana Umunyamabanga Nshingwabikorwa w'Umurenge wa :sector;",
            "Bwana Umuyobozi w'Agateganyo wa OSC, Umujyi wa Kigali;",
        ],
    ],

    /* ----------------------------------------------------------
       Clauses whose wording the Chief Inspector has not yet approved.

       Held here rather than written into the clause text itself. The
       marker used to be part of the paragraph - "[UMWANDIKO NTIWEMEJWE]"
       in front of the Kinyarwanda - which was harmless only while nothing
       rendered these clauses. Now that the screen, the print view and the
       Word export all read the same assembly, that marker would have been
       served on a signed letter to a business. The caution belongs in
       front of the officer, not on the paper.
       ---------------------------------------------------------- */
    'unapproved' => ['fine', 'closure_temporary'],

    /* ----------------------------------------------------------
       Clause wording that differs by inspection type.

       The findings paragraph is the clearest case: for a building or a
       petrol station it says that fire-prevention equipment was found
       missing, which is simply untrue of a wastewater inspection or a road
       corridor. Keyed by inspection type code, then by clause key; a
       clause not overridden uses the general wording in 'clauses'.
       ---------------------------------------------------------- */
    'clause_overrides' => [

        'building' => [
            'inspection' => 'Dushingiye ku bugenzuzi bwakozwe ku wa :inspection_date '
                . 'mu nyubako yanyu (:premises) iherereye mu murenge wa :sector '
                . 'mu kibanza gifite UPI: :upi yasuwe bikagaragara ko bimwe mu bikoresho '
                . "nkenerwa byifashishwa mu gukumira inkongi z'umuriro no kurinda umutekano bibura;",
        ],

        'petrol' => [
            'inspection' => 'Dushingiye ku bugenzuzi bwakozwe ku wa :inspection_date '
                . 'mu kigo cyanyu cya lisansi (:premises) giherereye mu murenge wa :sector '
                . 'mu kibanza gifite UPI: :upi yasuwe bikagaragara ko bimwe mu bikoresho '
                . "nkenerwa byifashishwa mu gukumira inkongi z'umuriro no kurinda umutekano bibura;",
        ],

        'waste_water' => [
            'inspection' => 'Dushingiye ku bugenzuzi bwakozwe ku wa :inspection_date '
                . "ku buryo bwo gucunga amazi mazi mu kigo cyanyu (:premises) "
                . 'giherereye mu murenge wa :sector mu kibanza gifite UPI: :upi, '
                . "hakagaragara ko bimwe mu bisabwa n'amategeko bitubahirijwe;",
        ],

        'construction' => [
            'inspection' => 'Dushingiye ku bugenzuzi bwakozwe ku wa :inspection_date '
                . "ku mirimo y'ubwubatsi iri gukorwa (:premises) iherereye mu murenge "
                . 'wa :sector mu kibanza gifite UPI: :upi, hakagaragara ko bimwe mu '
                . "bisabwa n'uruhushya rw'ubwubatsi bitubahirijwe;",
        ],
    ],

    /*
    | The salutation is a word, not a punctuated line.
    |
    | These carried their own semicolon, which read correctly on the line
    | above the body and nowhere else. The forms also use ${salutation} in
    | the address block - "${salutation} ${owner}" - so an envelope line
    | came out as "Bwana/Madamu; MURERWA ANNET", and a form writing
    | "${salutation};" on the salutation line printed it twice over.
    |
    | Punctuation belongs to the place the word is used, so the word is
    | kept plain here and nothing has to strip it back off.
    */
    'salutation' => [
        'male'    => 'Bwana',
        'female'  => 'Madamu',
        'company' => 'Bwana/Madamu',
    ],

    /* ----------------------------------------------------------
       How the unit's forms spell their markers.

       The forms were written by hand over time and do not agree with each
       other about what a marker is called: the construction fine notice
       asks for ${permit_issue_date} and ${inspection date} - with a space
       in it - where the platform holds permit_date and insp_date, and the
       building fine notice asks for ${inspectiondate} and ${fineamount}
       for the same two facts. One of them carries ${fault_number)}, with
       the bracket typed by mistake.

       Rather than correct the approved files, which are the record of what
       the unit signed off and are read and never written, each spelling is
       named here against the fact it means. A form therefore fills as its
       author intended it to, and the file an officer opens in Word is
       still byte for byte the one the unit approved.

       Keyed by the spelling in the form, valued by the fact in
       LetterTemplateController::fields().
       ---------------------------------------------------------- */
    'marker_aliases' => [

        /* construction/letter_fine.docx. The unit has since corrected two
           of this form's typos itself - ${fault_number)} lost its stray
           bracket and the reference line its stray "2" - so only the
           spellings below are still in use. The bracket is kept named
           because older copies of the form are still about, and an alias
           for a marker nobody writes any more costs nothing.

           ${Building_category} is this form's own spelling, capitalised
           and underscored - different from ${Buildingcategory} below,
           which is building/letter_fine.docx's. Two forms, two spellings,
           same fact. */
        'inspection date'   => 'insp_date',
        'permit_issue_date' => 'permit_date',
        'fault_number)'     => 'fault_number',
        'District'          => 'district',
        'Sector'            => 'sector',
        'Building_category' => 'building_category',

        /* building/letter_fine.docx */
        'inspectiondate'    => 'insp_date',
        'faultnumber'       => 'fault_number',
        'faultname'         => 'fault_name',
        'fineamount'        => 'fine_amount',
        'money_wordsi'      => 'fine_amount_words',
        'ownername'         => 'owner',
        'Buildingcategory'  => 'building_category',
    ],

    /* ----------------------------------------------------------
       Markers a form wrote in plain braces.

       A TemplateProcessor fills ${marker} and nothing else, so {marker}
       is printed as it stands - "Bwana/Madamu Muyobozi{ownername}" went out with
       the braces showing. Named here, these are promoted to ${marker} in
       the working copy the platform fills, never in the approved file.

       Listed explicitly rather than promoting every brace found, because
       a letter is free text and a brace in it is not necessarily a marker.
       ---------------------------------------------------------- */
    'plain_brace_markers' => ['ownername', 'Buildingcategory'],

    /* ----------------------------------------------------------
       Salutations a form typed out instead of marking.

       The body of a letter is found between the salutation standing on a
       line of its own and the closing. Three of the unit's forms mark that
       line ${salutation}; building/letter_fine.docx has "Madam/Bwana,"
       typed into it, so the body could not be found at all and the whole
       form was unusable - which is why a building fine notice was being
       written from the clauses instead of from the unit's own letter.

       A line matching one of these is treated as the salutation and, in
       the working copy only, becomes the marker - so the body is found and
       the salutation prints as the one the officer chose rather than as
       whichever was typed into the file.
       ---------------------------------------------------------- */
    'salutation_lines' => [
        'Madam/Bwana,', 'Madamu/Bwana,', 'Bwana/Madamu,',
        'Madam/Bwana;', 'Madamu/Bwana;',
    ],

    /*
    |--------------------------------------------------------------------------
    | Facts a letter cannot do without
    |--------------------------------------------------------------------------
    |
    | By marker rather than by clause, because a letter whose body is the
    | officer's own wording has no clauses to name - but it still has to
    | state the thing that makes it the letter it claims to be. A notice of
    | fine with no amount is not a notice of fine, so the paragraph is
    | dropped and the export refuses rather than printing a sentence with a
    | hole where the money should be.
    |
    | 'requires' under 'types' does the same by clause key, and still
    | governs letters assembled from the clause sequence.
    |
    */

    'requires_markers' => [
        /* The amount, and - where the form prints it - the amount written
           out in words.

           Only a form that asks for the words can be short of them, so
           naming them here does not hold the petrol-station fine notice to
           something its own form never prints: a fact a form does not
           mention is never omitted, so never missing. The building fine
           notice does print them, and without them the whole paragraph
           imposing the fine is dropped - the letter would go out stating
           no amount, no payment through the RRA portal and no seven-day
           deadline, and nothing on the page would say so. */
        /* And the fault, where the form names one. A notice of fine citing
           no fault is not a notice of fine: it imposes a penalty for
           nothing in particular. Only a form that marks the fault can drop
           it, so this does not hold the petrol-station notice - which
           cites the inspection rather than a numbered fault - to something
           its form never prints. */
        'fine'              => ['fine_amount', 'fine_amount_words', 'fault_number'],
        'extension'         => ['reply_date'],
        'closure_permanent' => [],
        'closure_temporary' => [],
        'enforcement'       => [],
        'clearance'         => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | What a letter of this kind must actually say
    |--------------------------------------------------------------------------
    |
    | Narrower than 'requires_markers' above, and asking a different
    | question of a different failure.
    |
    | 'requires_markers' is about a paragraph dropped for want of a fact:
    | the fine is unknown, the paragraph goes, the export refuses. It lists
    | every fact whose absence should be fatal, including facts a form needs
    | only because of how it words things - the building notice prints the
    | amount in words as well as in figures, so without the words its whole
    | payment paragraph is dropped and that must refuse.
    |
    | This is about a form with nowhere to put a fact at all. The amount is
    | what makes a notice of fine a notice of fine; the words are one form's
    | way of stating it. So only the amount is named here, and a form that
    | states the amount in figures alone is not accused of hiding it.
    |
    | LetterBody reports these as 'unstated' and the screens caution on
    | them. It is deliberately not a refusal: which form a letter is written
    | on is the unit's decision.
    |
    */
    'must_state' => [
        'fine' => ['fine_amount'],
    ],

    /*
    |--------------------------------------------------------------------------
    | How the exported Word letter is laid out
    |--------------------------------------------------------------------------
    |
    | The body of an exported letter is not the paragraphs the form shipped
    | with: those are removed and one is cloned per paragraph of the letter,
    | so that a letter with four paragraphs gets four and one with seven
    | gets seven. The clones inherit the form's face and justification,
    | which is the point - but they cannot inherit its spacing, because the
    | form spaced its paragraphs with empty paragraphs between them and
    | those are part of what gets removed. So every paragraph ran into the
    | next one.
    |
    | Spacing is therefore stated here and set on each paragraph as real
    | Word paragraph spacing, which also survives an officer editing the
    | letter afterwards in a way empty paragraphs would not.
    |
    | 'font_size' is applied to the whole exported document, not only the
    | body, so the letter is one size throughout rather than a body in one
    | size inside stationery in another.
    |
    | Nothing here is written to the approved forms. They are read, never
    | written; this applies to the working copy that becomes the export.
    |
    */
    /*
    |--------------------------------------------------------------------
    | Reading an imported letter on screen
    |--------------------------------------------------------------------
    |
    | An imported letter is read back as bare paragraph text, which drops
    | the tables, the lists, the formatting and anything in an image - and
    | a .doc it cannot read at all, so the reviewer is sent to Word to read
    | a letter the platform is holding.
    |
    | LibreOffice converts either format to HTML, which the screen can show
    | whole. It is optional throughout: where it is not installed, every
    | screen falls back to the paragraph text it has always shown, and a
    | letter stays readable on a machine that has no converter. See
    | App\Services\LetterRender.
    |
    | 'binary' names the executable outright, for an installation that put
    | it somewhere of its own. Left empty, 'search' is tried in order.
    |
    */
    'preview' => [

        'binary' => env('LIBREOFFICE_BINARY'),

        /* Where LibreOffice puts itself. The Windows paths are for a
           developer's machine; the rest are what a Linux server gets from
           its package manager.
           soffice.com before soffice.exe: on Windows the .exe is a GUI
           binary that hands off and returns at once, so the caller can
           read the output directory before anything has been written to
           it. The .com is the console wrapper, which waits. */
        'search' => [
            'C:\Program Files\LibreOffice\program\soffice.com',
            'C:\Program Files\LibreOffice\program\soffice.exe',
            'C:\Program Files (x86)\LibreOffice\program\soffice.com',
            'C:\Program Files (x86)\LibreOffice\program\soffice.exe',
            '/usr/bin/soffice',
            '/usr/bin/libreoffice',
            '/usr/local/bin/soffice',
            '/snap/bin/libreoffice',
            '/Applications/LibreOffice.app/Contents/MacOS/soffice',
        ],
    ],

    'word' => [

        /* Points. Word stores half-points, so 10.5 becomes w:sz 21. */
        'font_size' => 10.5,

        /* Points of space after each body paragraph, in place of the empty
           paragraphs the forms used. */
        'space_after' => 10,

        /* Multiple of single line spacing, as Word's own 1.15. */
        'line_spacing' => 1.15,

        /* The inspector's own list is set left rather than justified.
           Justifying a short numbered line stretches the words across the
           page to meet a right margin that is not there, which reads as a
           mistake - and these are list items, not prose. */
        'list_alignment' => 'left',

        /* And the prose is justified, as the unit's forms set it. */
        'text_alignment' => 'both',
    ],

    'closing' => 'Mugire amahoro.',

    /* ----------------------------------------------------------
       Distribution list. The district line is filled from the
       premises being inspected.
       ---------------------------------------------------------- */
    'copies' => [
        "Bwana Umuyobozi w'Umujyi wa Kigali;",
        "Bwana/Madamu Umuyobozi w'Umujyi wa Kigali Wungirije (Bombi);",
        "Madamu Umuyobozi Mukuru w'Ibikorwa by'Umujyi wa Kigali;",
        "Bwana Umuyobozi Mukuru w'Urwego Ngenzuramikorere;",
        "Bwana Umuyobozi Nshingwabikorwa w'Akarere ka :district;",
        "Bwana Umuyobozi Nshingwabikorwa w'Umurenge wa :sector.",
    ],
    /*
     * Who is copied on an enforcement letter.
     *
     * An enforcement notice is not only between the City and the
     * premises: the list states who else has been told, which is part of
     * the record. :district and :sector are filled from the premises.
     */
    'distribution' => [
        "Bwana Umuyobozi w'Umujyi wa Kigali;",
        "Bwana/Madamu Umuyobozi w'Umujyi wa Kigali Wungirije (Bombi);",
        "Madamu Umuyobozi Mukuru w'Ibikorwa by'Umujyi wa Kigali;",
        "Bwana Umuyobozi Mukuru w'Urwego Ngenzuramikorere;",
        "Bwana Umuyobozi Nshingwabikorwa w'Akarere ka :district;",
        "Bwana Umuyobozi Nshingwabikorwa w'Umurenge wa :sector.",
    ],

    /* ----------------------------------------------------------
       Signatory — the Chief Inspector alone signs correspondence.
       ---------------------------------------------------------- */
    'signatory' => [
        'role'  => 'Chief Inspector',
        'title' => 'Chief Inspector',
    ],
    /* ----------------------------------------------------------
       The approved .docx, by inspection type and letter type.

       A letter about a petrol station, an occupied building, a
       wastewater system and a road corridor are four different
       documents: they cite different instruments, address different
       obligations and are laid out differently on the page. One file
       per letter type was therefore never enough - the file has to be
       chosen by the inspection it came out of as well.

       Keys are inspection type codes from config/inspection_types.php;
       within each, letter type codes from 'types' above. A letter type
       absent from an inspection type, or present as null, has no
       approved form yet: the letter cannot be drafted for it, and
       LetterTemplates reports it as outstanding rather than quietly
       serving a different premises' wording.

       Files live in storage/app/templates/, in a folder per inspection
       type. They used to sit in one flat directory, which is why the
       petrol-station forms were the only ones that could be named: a
       second letter_no_fine.docx had nowhere to go. The folder is part of
       the value here, so two inspection types can each have their own
       form of the same letter under the same filename.
       ---------------------------------------------------------- */
    'templates' => [

        /* Occupied buildings now have their own enforcement notice, which
           cites the general building instruction.

           They were previously pointed at the petrol-station files, which
           cite the RURA regulation governing fuel stations - so an
           occupied building was served a letter resting on an instrument
           that has nothing to do with it. The screen never showed this,
           because it assembled the building clauses instead; only the
           exported file carried it, which is the half nobody was reading.

           'fine' is still absent. The file the unit supplied for it
           (building/letter_fine.docx) cannot be filled: its body cannot be
           located, several of its markers are spelled in ways nothing
           fills, and its fault-and-fine table is a pasted EMF picture
           rather than a table, so no value can be put into it. It is left
           out rather than named, because a named file that cannot be
           filled would print a letter full of markers.

           Both defects are now repaired as the form is read rather than in
           the file - the typed salutation becomes the marker, so the body
           can be found, and the plain-brace markers are promoted - so the
           unit's own building fine notice is what a building fine notice
           now is. Its fault-and-fine table is still a pasted EMF picture
           and nothing can fill that; it prints as the unit drew it. */
        'building' => [
            'enforcement' => 'building/letter_no_fine.docx',
            'fine'        => 'building/letter_fine.docx',
        ],

        'petrol' => [
            'enforcement'       => 'petrol/letter_no_fine.docx',
            'fine'              => 'petrol/letter_fine.docx',
            'closure_temporary' => 'petrol/letter_closure_temporary.docx',
            'closure_permanent' => 'petrol/letter_closure_permanent.docx',
        ],

        /* Ongoing construction fills the unit's own file, at the unit's
           instruction.

           Its marker spellings are handled by 'marker_aliases' below -
           ${permit_issue_date}, ${inspection date}, ${fault_number)} and
           ${District} are all named there against the facts they mean -
           and the file fills with no marker left showing.

           One thing to know about this form: it does not state the fine.
           Its body runs authority, permit and report, the faults and their
           penalty citation, "Bityo murasabwa ibi bikurikira:", and then
           straight into ${recommendations}. There is no amount, no payment
           through https://localgov.rra.gov.rw/ and no seven-day deadline -
           all three of which the unit's earlier Ongoing.docx carried, and
           all three of which building/letter_fine.docx still carries.

           That is the unit's form and the unit's decision. But it is not
           something the platform can let pass unremarked, because
           'requires_markers' catches a paragraph dropped for want of a
           fact and cannot catch a fact the form never mentions. So
           LetterBody reports it as 'unstated' and the officer and every
           reviewer are told, on the screen they sign from, that this
           notice of fine does not state a fine. See partials/letter-cautions.

           The clause wording that was standing in for this form is kept in
           'clauses' below - permit_and_report, faults_found,
           required_actions, fine_payment - and is what to restore the
           'bodies' entry to if the full wording is wanted again. */
        'construction'     => [
            'fine' => 'construction/letter_fine.docx',
        ],

        /* Awaiting approved wording from the unit. Listed by name so the
           gap is visible on the templates page rather than discovered by
           an officer halfway through drafting. */
        'desk_review'      => [],
        'waste_water'      => [],
        'road_register'    => [],
        'road_inspection'  => [],
    ],

    /* ----------------------------------------------------------
       The four letters every inspection type is expected to have, in
       the order they escalate. Used by the templates page to say what
       is still outstanding, and by the drafting form to say what can be
       written today.
       ---------------------------------------------------------- */
    'required_types' => [
        'enforcement',
        'fine',
        'closure_temporary',
        'closure_permanent',
    ],
];