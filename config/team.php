<?php

return [

    /*
     * Who may be put on an inspection team.
     *
     * An inspection team is the officers who went to the premises and who
     * will sign the report for it. That is field work, so the roles that
     * oversee, approve or administer are not offered: a Chief Inspector,
     * a Mayor, the DEA, a Secretary, a Recovery Officer or an administrator
     * does not attend an inspection, and listing them would put names on a
     * signature block that nobody expects to sign.
     *
     * The Director of Inspection is here because a Director does attend,
     * and signs as an inspector when they do - their approval of the report
     * is a separate act under report.approve.
     */
    'eligible_roles' => [
        'Inspector',
        'Senior Inspector',
        'Director of Inspection',
    ],

];
