<?php

/*
|--------------------------------------------------------------------------
| The Premises Owner Portal
|--------------------------------------------------------------------------
|
| An inspection is served on a business, and the business has always had
| something to say about it. Until now it said it on paper, or on the
| telephone, or to the officer standing in front of it - and whatever it
| said reached the file only as a line an inspector typed in afterwards
| (inspections.owner_recommendations). The portal gives that answer a
| place of its own: the owner's words, the owner's photographs, with the
| owner's name on them and a timestamp nobody in the Unit wrote.
|
| It is a portal and not an account. A premises owner is not a member of
| staff, is invited once about one inspection, and will very likely never
| come back; handing them a credential on this platform would be a
| standing key to a system they have no business in, and an account to
| deactivate afterwards that nobody will remember to deactivate. So the
| invitation itself is the credential - see App\Models\OwnerInvitation -
| and it opens one inspection, for one period, and then stops working.
|
| Everything here is a period, a count or a limit. Who may invite is a
| permission (owner.invite, see RolePermissionSeeder) and is not settled
| in a config file; what an owner may do once inside is settled by the
| controllers, because it is a rule and not a setting.
|
*/

return [

    /*
    |----------------------------------------------------------------------
    | How long an invitation link works
    |----------------------------------------------------------------------
    |
    | Two separate periods, and they are not the same thing.
    |
    | The DEADLINE is what the owner is being asked to meet: answer by this
    | date. The officer sets it on the invitation form, because it depends
    | on what was found - a fire exit blocked today is not a repainting
    | schedule - and these are only the bounds the form will accept and
    | the figure it offers first.
    |
    | The LINK's own life is `grace_days` past that deadline, and exists
    | for one reason: an owner who submits at 23:50 on the last day and
    | then wants to look at what they sent should be able to. The link
    | stops accepting work at the deadline either way; the grace only
    | keeps the page readable.
    |
    */
    'response_days' => [
        'default' => 14,
        'minimum' => 3,
        'maximum' => 90,
    ],

    'grace_days' => 7,

    /*
    |----------------------------------------------------------------------
    | The reminder
    |----------------------------------------------------------------------
    |
    | Sent once, this many days before the deadline, by owners:remind -
    | see routes/console.php. Once and not daily: a deadline that emails
    | every morning is a deadline people filter, and the Unit has to be
    | able to say it gave one reminder rather than harassed a business.
    |
    | An invitation already submitted is never reminded. One whose
    | deadline is nearer than this when it is issued is not reminded
    | either - the invitation itself is the reminder at that range.
    |
    */
    'reminder_days_before' => 3,

    /*
    |----------------------------------------------------------------------
    | Proving the address
    |----------------------------------------------------------------------
    |
    | The link is unguessable, but a link can be forwarded, and an
    | inspection names a business and what was found at it. So opening the
    | link proves nothing on its own: a code goes to the registered address
    | and has to come back before any finding is shown.
    |
    | Short-lived and few attempts, because a six-digit code is a million
    | guesses and a patient script would walk it. `attempts` is counted on
    | the invitation itself, not in a cache, so it survives a cache flush
    | and so an officer can see on the review screen that somebody was
    | guessing.
    |
    */
    'otp' => [
        'length'        => 6,
        'ttl_minutes'   => 10,
        'max_attempts'  => 5,
        /* How long a verified session may stay open. An owner filling in
           a checklist on a phone, finding photographs, being interrupted:
           two hours is a working afternoon. Shorter than it sounds, since
           saving a draft is one click and the session reopens on another
           code. */
        'session_minutes' => 120,
        /* A fresh code may be asked for this often and no more. Protects
           the owner's inbox as much as our mail server. */
        'resend_seconds' => 60,
    ],

    /*
    |----------------------------------------------------------------------
    | Evidence the owner uploads
    |----------------------------------------------------------------------
    |
    | Photographs of what has been put right, and documents that show it -
    | a service contract, a waste collection receipt, a laboratory result.
    |
    | The allowed types are stated as both an extension and a media type,
    | and App\Services\OwnerEvidenceStore checks the file's actual content
    | as well: a .jpg is only a .jpg if it decodes as an image. Nothing
    | that can execute is on this list and nothing should ever be added to
    | it - these files are served back to inspectors by a controller, and
    | an office that opens a city's evidence folder is exactly who a
    | planted file is waiting for.
    |
    */
    'uploads' => [
        'max_files'       => 10,
        'max_file_kb'     => 8192,
        'images' => [
            'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'mimes'      => ['image/jpeg', 'image/png', 'image/webp'],
        ],
        'documents' => [
            'extensions' => ['pdf'],
            'mimes'      => ['application/pdf'],
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | Asking for more time
    |----------------------------------------------------------------------
    |
    | The owner may ask once; an officer holding owner.invite decides. It
    | is never automatic - a deadline a business can extend by asking is
    | not a deadline - and it is never silent: the decision is emailed and
    | both the request and the answer are kept in owner_invitation_events.
    |
    */
    'extension' => [
        'max_days'        => 30,
        'requests_allowed' => 1,
    ],

];
