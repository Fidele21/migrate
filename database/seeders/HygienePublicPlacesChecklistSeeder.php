<?php

namespace Database\Seeders;

/**
 * Chapter III: Hygiene in Public Places.
 *
 * Chapter III of the hygiene instructions, the largest: fourteen kinds of
 * public place, from a restaurant to a prison, each with its own list of
 * questions. The officer chooses the kind on the form and the platform
 * serves the matching checklist.
 *
 * Petrol Stations appears here as well as under Fire Prevention. They are
 * two different inspections of the same place: Fire Prevention asks about
 * separation distances and firefighting systems, this asks whether the
 * lavatories are clean and the forecourt is paved.
 *
 * See HygieneChecklistSeeder for how a chapter is published, and
 * config/hygiene.php for the kinds this chapter covers.
 */
class HygienePublicPlacesChecklistSeeder extends HygieneChecklistSeeder
{
    protected function typeCode(): string
    {
        return 'hyg_public_places';
    }

    protected function checklists(): array
    {
        return [

            /* III-1 Restaurants — 42 items. */
            'restaurants' => ['1', 'Hygiene in Restaurants (Articles 21-26)', [
                'Building not designed for residential use',
                'Located far from waste storage (at least 1 km from waste landfill)',
                'Located far away from residential houses',
                'Building has occupation permit',
                'Surroundings free of dust or mud (pavers or garden)',
                'Has water storage and rain water harvesting system',
                'Fitted with waste water treatment system',
                'Building painted cream',
                'Built with durable construction materials with finishing operations',
                'Kitchen/premises has good ventilation',
                'Kitchen floor paved with tiles; walls tiled up to 1.5 m height',
                'Kitchen has fume and heat extraction system',
                'Dish-washing area equipped with water heater and running water',
                'Store has adequate lighting, ventilation, shelves and pallets',
                'Has a dining area',
                'Separate male/female lavatories for clients and staff',
                'Has a changing room for staff',
                'Has a fire prevention and fighting system',
                'Has hand washing facility before the kitchen',
                'Staff maintain body hygiene and are free of communicable diseases',
                'Staff undergo medical check-up before starting work and every 4 months',
                'Kitchen staff wear uniform (white apron, hat and shoes)',
                'Staff maintain personal cleanliness (cut nails, no nail polish, no rings)',
                'All staff wear clean uniform',
                'Restaurant has a hand washing facility for staff',
                'At least one staff member is professionally qualified',
                'Has an aluminium kitchen table',
                'Has a pedal dustbin',
                'Has a glass-door cabinet for cutlery storage',
                'Has hand washing facility with cold and warm water',
                'Has a liquid soap dispenser',
                'Has a hand dryer',
                'Has a water heater for the shower',
                'Has sufficient refrigerators to separate animal/water/plant products',
                'Has fire fighting equipment',
                'Table napkins are not cut into pieces',
                'Table cutlery is at least 3 times the number of clients',
                'Has a waste transportation contract with a company/cooperative',
                'Operator has authorization from District',
                'Food transport far from premises authorisation',
                'Has appropriate equipment for transporting cooked food (temperature control)',
                'Has appropriate dedicated vehicle for cooked food (not used for other purposes)',
            ]],

            /* III-2 Lodges — 25 items. */
            'lodges' => ['2', 'Hygiene in Lodges (Articles 27-29)', [
                'Building designated for lodge business',
                'Has occupation permit',
                'Has water and electricity',
                'Has waste water treatment system',
                'Has a lavatory and a shower in every room',
                'Has a laundry area and ironing board',
                'Has sufficient natural or modern air conditioning',
                'Has sufficient lighting system',
                'Surrounded by a garden or pavers (no dust)',
                'Has warm water',
                'Has mechanism for insect/pest prevention (mesh screens)',
                'Has rain water harvesting system',
                'Bedrooms painted cream/white color',
                'Has a fire fighting system',
                'Beds and mattresses stable (max 2 beds per room)',
                'At least two beddings for each bed',
                'Has white bedsheets',
                'Has a table and two chairs in each room',
                'Has a dustbin in each room and another in the lavatory',
                'Has bedroom slippers for each client',
                'Has a first aid box',
                'Has washing/ironing equipment, beddings and bath towels',
                'Has fire fighting equipment',
                'Has a contract with a waste transportation cooperative/company',
                'Operator has authorization from District',
            ]],

            /* III-3 Bars — 28 items. */
            'bars' => ['3', 'Hygiene in Bars (Articles 30-34)', [
                'Building not designed for residential use',
                'Located far from a residential place',
                'Has occupation permit',
                'Has at least four (4) lavatories',
                'Floor, walls and ceiling well finished',
                'Dust-free compound (garden or pavers)',
                'Has sufficient natural or modern air conditioning',
                'Has sufficient lighting system',
                'Has sufficient parking (at least 1/3 of seating capacity)',
                'Has a distant designated smoking area with a sign',
                'Has an industrial sink with running hot and cold water',
                'Sound-proofing system where music concerts take place',
                'Has a waste storage area before transportation',
                'Has a staff changing room',
                'Has a wash basin with soap dispenser and hand dryer',
                'Has a pedal dustbin located away from drinking area',
                'Has a contract with a waste transportation cooperative/company',
                'Grill has tiled baking stones',
                'Meat is kept in a cold room',
                'Meat is not touched by flies',
                'Has a chimney to carry off smoke',
                'Spits are used once and thrown away',
                'Grill mesh is made of Stainless steel',
                'Staff maintain personal hygiene and keep clothes clean',
                'Catering staff wear uniform (white apron, closed-toe shoes)',
                'Staff undergo medical check-up before work and every 4 months',
                'Beverages sold have a certificate of compliance with quality standards',
                'Operator has authorization from District',
            ]],

            /* III-4 Marketplace — 27 items. */
            'marketplace' => ['4', 'Hygiene in Marketplace (Articles 35-39)', [
                'Market is well constructed with durable',
                'Has designated space per goods type with signage',
                'Has sufficient water',
                'Has sufficient and separate lavatories for men/women',
                'Rain water pipes connected to appropriate drainage system',
                'Has appropriate waste containers',
                'Has sufficient electricity',
                'Has a separate known space for selling fish',
                'Fruits and vegetables are sold on clean tables',
                'Has an appropriate space where milk is sold',
                'Lavatories are sufficient and clean',
                'Has permanent staff in charge of hygiene',
                'Every seller maintains hygiene of workplace and pays hygiene contributions',
                'Hygiene staff wear uniform (gloves, boots, mask), have shower access and health insurance',
                'Market authority addresses issues causing poor hygiene',
                'Market authority designates waste storage space with daily transport',
                'Waste sorted by type (biodegradable, non-biodegradable, hazardous)',
                'Market authority designates a daily hygiene advisor',
                'Goods (especially foodstuffs) placed on tables with separate storage for non-sale items',
                'Meat/fish sale area does not jeopardize other vendors, has water and electricity',
                'Fish/meat preparation done at designated constructed area',
                'Meat/fish vendors have a freezer, goods inspected before sale',
                'Meat/fish staff wear uniform (white hat, apron, boots), medical check every 4 months',
                'Plastic/metal lidded containers used for inedible material storage',
                'Fly/insect trap present where meat/fish is sold',
                'Meat transported using dedicated vehicles',
                'Only permitted animals (chickens/poultry, rabbits) sold, kept in cages',
            ]],

            /* III-5 Health Facilities — 22 items. */
            'health_facilities' => ['5', 'Hygiene in Health Facilities (Articles 40-44)', [
                'Facility has an operating authorization from competent authority',
                'Building has occupation permit',
                'Has good ventilation system',
                'Has sufficient lighting system',
                'Has water and electricity',
                'Has separate lavatories for men/women',
                'Has separate showers and hand washing facilities for men/women',
                'Has rain water harvesting system',
                'Has waste water treatment system',
                'Has fire prevention and fighting system',
                'Not designed for residential use; surroundings free of dust/mud',
                'Has a sterilizer',
                'Has disinfectants',
                'Has a medical storage cabinet',
                'Has enough pedal dustbins',
                'Has sharps disposal containers (safety box)',
                'Has sufficient hand dryers',
                'Has vaccine storage',
                'Has a medical waste treatment system',
                'Has a contract with a registered medical waste transportation company',
                'Waste is sorted according to its type',
                'Staff wear uniform',
            ]],

            /* III-6 Hair Salons — 18 items. */
            'hair_salons' => ['6', 'Hygiene in Hair Salons (Articles 45-48)', [
                'Operator has authorization from competent authority',
                'Building not designed for residential use',
                'Has occupation permit',
                'Surroundings free of dust or mud',
                'Has water and electricity',
                'Has separate lavatories for men/women',
                'Has rain water harvesting system',
                'Has waste water treatment system',
                'Has fire prevention and fighting system',
                'Has good ventilation and adequate lighting',
                'Has a sterilizer',
                'Has a waste disposal bin',
                'Has detergents',
                'Has a water heater',
                'Has disinfectants',
                /* The source wraps this one across three lines and runs
                   "from" into "state". Tidied; the requirement is not
                   touched. */
                'Staff have medical certificate from a state-owned health facility '
                    . 'testifying that they have no communicable diseases',
                'Staff undergo medical check-up every 4 months',
                'Staff wear uniform',
            ]],

            /* III-7 Schools — 41 items. */
            'schools' => ['7', 'Hygiene in Schools (Articles 49-55)', [
                'School has an authorization from competent authority',
                'Building has occupation permit',
                'Has good ventilation and adequate lighting',
                'Has water and electricity',
                'Has separate lavatories for men/women',
                'Has rain water harvesting system',
                'Has waste water treatment system',
                'Has fire prevention and fighting system',
                'Building not designed for residential use',
                'Building is fenced',
                'Forest/trees planted on the school perimeter',
                'Surroundings free of dust or mud',
                'Hostels have sufficient water and electricity',
                'Hostels have reservoir systems for water storage',
                'One bed provided for each student',
                'Kitchen is well constructed and furnished',
                'Has students\' laundry (lavoir) and drying area',
                'Has appropriate and sufficient showers',
                'Has sufficient lavatories',
                'Has adequate deodorizers and insect repellents in lavatories',
                'Hand washing facility available after using lavatories',
                'Hostels are single-sex; pesticide spraying done every 4 months',
                'Kitchen utensils comply with Article 22 provisions',
                'Hand washing facility near lavatories and refectory',
                'Has a dustbin in every classroom',
                'Has a waste container for classroom waste',
                'Has fire fighting equipment',
                'Has cabinets for kitchen and refectory utensils',
                'Permanent cleaning services, especially classrooms and lavatories',
                'Has a contract with waste transportation cooperative/company',
                'Has appropriate containers for disaggregated waste storage',
                'Hygiene and environment clubs established',
                'Refectory maintains hygiene',
                'Refectory has clean tables',
                'Refectory has dining chairs',
                'Refectory has cement floors',
                'Refectory has clean walls',
                'Refectory has drinking water',
                'Table cutlery washed with warm water/soap, sufficient for replacement; no plastic dishes',
                'School staff wear uniform',
                'Catering staff comply with Article 23 provisions',
            ]],

            /* III-8 Bus Stations — 8 items. */
            'bus_stations' => ['8', 'Hygiene in Bus Stations (Article 56)', [
                'Bus station is paved with concrete',
                'Has waste containers, with waste transported daily',
                'Has a covered and clean passenger shelter',
                'Has separate lavatories for men/women',
                'Has a waste water treatment system',
                'Has a sufficient water supply system',
                'Has water conservation and rain water harvesting system',
                'Has fire prevention and fighting system',
            ]],

            /* III-9 Prisons — 23 items. */
            'prisons' => ['9', 'Hygiene in Prisons (Articles 57-59)', [
                'Building has occupation permit',
                'Has electricity and water',
                'Surroundings free of dust or mud (garden or pavers)',
                'Has separate lavatories for men/women',
                'Has rain water harvesting system',
                'Has waste water treatment system',
                'Has fire prevention and fighting system',
                'Has sufficient and clean showers',
                'Has an ironing facility',
                'Has a laundry and dryers area',
                'Laundry area designed as such and secluded',
                'Kitchen walls tiled up to 1.5 m',
                'Rooms have good ventilation and adequate lighting',
                'Building is fenced',
                'Has a cabinet for cutlery',
                'Has water heater equipment',
                'Has fire fighting equipment',
                'Has waste storage equipment',
                'Has hand washing equipment',
                'Pesticide spraying carried out at least every 3 months',
                'Has a contract with cooperative/company for waste transportation (if unable to self-manage)',
                'Has a drinking water supply system',
                'Has cutlery and utensil washing equipment',
            ]],

            /* III-10 Public Lavatories — 12 items. */
            'public_lavatories' => ['10', 'Hygiene in Public Lavatories (Article 60)', [
                'Has authorization issued by competent authority',
                'Has separate lavatories for men/women',
                'Complete cleanliness on floor, walls and ceiling',
                'Has hygiene permanent staff',
                'Has adequate lighting and good ventilation',
                'Has appropriate waste storage containers',
                'Has hand washing facility with soap and water',
                'Has hand dryers',
                'Has toilet paper',
                'Walls tiled up to 1.5 m, odor/fly-free, and doors lock from inside',
                'Odor/fly-free, and doors lock from inside',
                'Doors lock from inside',
            ]],

            /* III-11 Sauna — 18 items. */
            'sauna' => ['11', 'Hygiene in Sauna (Articles 61-63)', [
                'Sauna has authorization issued by competent authority',
                'Built where it does not interfere with other buildings/activities',
                'Constructed with durable materials',
                'Sauna room surface area is not below 16 m2',
                'Walls and ceiling coated with black oil-based paint',
                'Heat source area is not painted black',
                'Has a relaxation room and distant massage room (capacity 30 people)',
                'Has separate lavatories for men/women',
                'Has sufficient showers and changing rooms for men/women',
                'Chairs cleaned with disinfectants after each client',
                'Hygiene napkins/towels used only once',
                'Has a dustbin in the relaxation and massage rooms',
                'Has washing machine and ironing facility',
                'Slippers provided for every client',
                'A health professional inspects sauna users',
                'At least one physiotherapist present for massage services',
                'Sufficient hygiene maintained on floor, walls and ceiling',
                'Sauna measurements comply with required standards (Article 63 table)',
            ]],

            /* III-12 Swimming Pools — 24 items. */
            'swimming_pools' => ['12', 'Hygiene in Swimming Pools (Articles 64-66)', [
                'Has authorization issued by competent authority',
                'Constructed in concrete with clean tile',
                'Has clear depth marking',
                'Perimeter fitted with gutters for surface water drainage',
                'Built with rustproof materials',
                'Has a separate space for swimmers vs other activities',
                'Has a room for swimming suits and towels',
                'Has a lifeguard room',
                'Has separate changing rooms for men/women',
                'Has sufficient separate showers for men/women',
                'Has sufficient separate lavatories for men/women',
                'Has a hygiene equipment room',
                'Pool water is free of pathogens',
                'Water samples (Cl and PH) collected at least twice a day and displayed',
                'Cl levels maintained between 1.3 and 3',
                'PH levels maintained between 7.2 and 7.8',
                'Water is disinfected to prevent contamination',
                'Disinfectants used meet international standards',
                'Surface skimming of floating debris performed',
                'Continuous water filtration system in operation',
                'Water changed every 3 months (or when dirty); report approved by competent hygiene inspector',
                'Swimmers shower before swimming',
                'Water contains chemicals to kill incoming pathogens',
                'Qualified staff (biology/chemistry certificate + training) inspects water quality',
            ]],

            /* III-13 Petrol Stations — 8 items. */
            'petrol_stations' => ['13', 'Hygiene at Petrol Stations (Article 67)', [
                'Has occupation permit',
                'Has separate lavatories for men/women',
                'No dust or mud visible (garden or pavers)',
                'Has a sewage system for used water',
                'Has a solid waste storage container',
                'Has adequate fire prevention and fighting system',
                'Staff trained to use fire fighting equipment',
                'Has a contract with waste transportation cooperative/company',
            ]],

            /* III-14 Places of Worship — 13 items. */
            'places_of_worship' => ['14', 'Hygiene in Places of Worship (Article 68)', [
                'Building not designed for residential use',
                'Has occupation permit',
                'Has sufficient separate lavatories for men/women',
                'Has hand washing facility',
                'Has a general waste container',
                'Has a paved yard or garden',
                'Has a contract with cooperative/company for waste transportation',
                'Has a dustbin in the place of worship',
                'Has a rain water harvesting system',
                'Has a waste water treatment system',
                'Has a fire prevention and fighting system',
                'Building has a sound-proofing system',
                'Baptism water meets quality standards referred to in Article 66',
            ]],

        ];
    }
}
