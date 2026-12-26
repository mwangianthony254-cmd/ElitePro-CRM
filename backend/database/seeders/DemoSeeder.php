<?php

namespace Database\Seeders;

use App\Models\ClientFollowup;
use App\Models\Course;
use App\Models\LoyaltyBenefit;
use App\Models\LoyaltySetting;
use App\Models\Referrer;
use App\Models\Training;
use App\Models\MarketingAccount;
use App\Models\Placement;
use App\Services\ClientCare;
use App\Services\Reports;
use App\Services\Learning;
use App\Services\Setup;
use App\Models\ProjectPayment;
use App\Models\ProjectCost;
use App\Services\Quotations;
use App\Models\Quotation;
use App\Models\Assessment;
use App\Models\AssessmentQuestion;
use App\Models\BusinessTier;
use App\Models\Client;
use App\Models\Complaint;
use App\Models\Consultant;
use App\Models\Department;
use App\Models\Document;
use App\Models\Earning;
use App\Models\Employee;
use App\Models\Engagement;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\OnboardingStep;
use App\Models\PayAgreement;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PayrollRate;
use App\Models\Project;
use App\Models\Role;
use App\Models\SalesTarget;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Models\SupportPackage;
use App\Models\TaxCategory;
use App\Models\TaxRemittance;
use App\Models\User;
use App\Models\Visit;
use App\Services\AssessmentScoring;
use App\Services\Onboarding;
use App\Services\Pay;
use App\Services\Payroll;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Fictional businesses and people for development and training. Never runs in production. */
class DemoSeeder extends Seeder
{
    private array $users = [];

    private Carbon $now;

    public function run(): void
    {
        if (app()->isProduction() || ! config('sak.demo_password')) {
            throw new RuntimeException('Demo data needs a non-production environment and SAK_DEMO_PASSWORD in .env.');
        }
        if (Client::exists()) {
            throw new RuntimeException('Demo data can only be loaded into an empty system. Run migrate:fresh --seed first.');
        }
        $this->now = Carbon::now();
        mt_srand(2026);
        $this->at(330);
        $this->people();
        $consultants = $this->consultants();
        $this->clients($consultants);
        $this->leads();
        $this->targets();
        Carbon::setTestNow();
        $this->national();
        $this->visits();
        $this->pay();
        $this->payroll();
        $this->quotations();
        $this->setup();
        $this->training();
        $this->clientCare();
        $this->marketing();
    }

    /** A new barbershop part way through its setup. Uses only what is already saved, so it can be run by itself. */
    public function setup(): void
    {
        if (Client::where('name', 'Crown and Blade Barbers')->exists()) {
            return;
        }
        $who = fn (string $email) => User::where('email', "$email@example.com")->firstOrFail();
        [$ops, $director, $finance] = [$who('operations'), $who('director'), $who('finance')];
        auth()->setUser($ops);
        $service = ServiceCategory::where('name', 'Business Setup')->value('id');
        $client = Client::create(['name' => 'Crown and Blade Barbers', 'category' => 'beauty_investor', 'status' => 'active', 'county' => 'Nairobi', 'client_since' => today()->subDays(60), 'account_manager_id' => $ops->id, 'description' => 'A premium barbershop planned for Kilimani.']);
        $owner = $client->contacts()->create(['name' => 'Baraka Otieno', 'position' => 'Owner', 'phone' => '+254733000201', 'email' => 'baraka@example.com', 'is_primary' => true]);
        $e = Engagement::create(['client_id' => $client->id, 'service_category_id' => $service, 'title' => 'Premium barbershop from plan to launch', 'contract_value' => 1200000, 'status' => 'converted', 'created_by' => $ops->id, 'decided_by' => $director->id, 'decided_at' => now()->subDays(58)]);
        $p = Project::create(['engagement_id' => $e->id, 'client_id' => $client->id, 'service_category_id' => $service, 'manager_id' => $ops->id, 'name' => $e->title, 'start_date' => today()->subDays(56), 'due_date' => today()->addDays(100), 'budget' => 600000, 'contract_value' => 1200000, 'priority' => 'high', 'status' => 'in_progress', 'notify_line' => true]);
        $team = Consultant::where('status', 'active')->orderBy('id')->take(3)->get();
        foreach ($team as $n => $c) {
            $p->assignments()->create(['consultant_id' => $c->id, 'role' => ['Setup lead', 'Systems and documents', 'Recruitment and training'][$n], 'allocation' => 10, 'assigned_by' => $ops->id]);
        }
        $setup = app(Setup::class);
        $setup->plan($p, array_keys(Setup::TEMPLATE), 10000000);
        $setup->invite($p, $owner, false);
        $stage = $p->milestones()->get()->keyBy('name');
        $name = fn (string $key) => Setup::TEMPLATE[$key][0];
        foreach (['location' => 1200000, 'design' => 450000, 'licensing' => 120000, 'fitout' => 4200000, 'equipment' => 2300000, 'software' => 180000, 'recruitment' => 90000, 'staff' => 110000, 'launch_plan' => 60000, 'launch' => 350000] as $key => $budget) {
            $stage[$name($key)]->update(['budget' => $budget]);
        }
        foreach (Setup::TEMPLATE as $key => $x) {
            $stage[$x[0]]->update(['consultant_id' => $team[in_array($key, ['structures', 'software', 'licensing', 'harmonization'], true) ? 1 : (in_array($key, ['recruitment', 'managers', 'staff'], true) ? 2 : 0)]->id]);
        }
        $pay = fn (string $title, int $amount, ?string $key) => $setup->savePayment($p, null, ['name' => $title, 'amount' => $amount, 'milestone_id' => $key ? $stage[$name($key)]->id : null]);
        $pay('Deposit', 480000, null);
        $pay('Location approved', 240000, 'location');
        $pay('Fit-out complete', 240000, 'fitout');
        $pay('Business launched', 240000, 'launch');
        $done = function (string $key) use ($p, $stage, $name, $setup, $ops) {
            $m = $stage[$name($key)];
            $p->tasks()->where('milestone_id', $m->id)->get()->each->update(['status' => 'done', 'progress' => 100, 'completed_at' => $m->due_date]);
            $p->deliverables()->where('milestone_id', $m->id)->get()->each->update(['status' => 'approved', 'submitted_at' => $m->due_date, 'approved_at' => $m->due_date, 'approved_by' => $ops->id]);
            $setup->toggle($m, $ops);
        };
        foreach (['consultation', 'discovery', 'assessment', 'scouting'] as $key) {
            $done($key);
        }
        $ask = fn (array $d) => $setup->ask($p, $d, $ops);
        $choice = $ask(['milestone_id' => $stage[$name('location')]->id, 'title' => 'Choose the location', 'details' => 'Both are ready to lease. Argwings Kodhek has better parking; Kilimani Road has more passing trade.', 'options' => ['Argwings Kodhek Road, 140 m²', 'Kilimani Road, 115 m²']]);
        $setup->answer($choice, ['answer' => 'approved', 'choice' => 'Argwings Kodhek Road, 140 m²'], $owner, 'link');
        $done('location');
        $done('structures');
        $started = fn (string $key, int $n) => $p->tasks()->where('milestone_id', $stage[$name($key)]->id)->orderBy('id')->first()->update(['status' => 'in_progress', 'progress' => $n]);
        $started('coaching', 75);
        $started('design', 90);
        $started('licensing', 50);
        $ask(['milestone_id' => $stage[$name('design')]->id, 'title' => 'Approve the interior design', 'details' => "Dark oak, brass and forest green, with eight chairs and a waiting bar.\nThe fit-out cannot start until you agree.", 'answer_by' => today()->addDays(3)->toDateString()]);
        $ask(['title' => 'Opening hours', 'options' => ['8 am to 8 pm, every day', '9 am to 9 pm, closed on Mondays'], 'answer_by' => today()->subDays(2)->toDateString()]);
        foreach ([['location', 'Rent deposit, three months', 'Argwings Court Ltd', 900000, 14], ['location', 'Lease legal fees', 'Wanjala Advocates', 65000, 13], ['design', 'First design payment', 'Studio Kijani', 200000, 9], ['licensing', 'Company registration', 'eCitizen', 10650, 8]] as [$key, $text, $supplier, $amount, $ago]) {
            ProjectCost::create(['project_id' => $p->id, 'milestone_id' => $stage[$name($key)]->id, 'description' => $text, 'supplier' => $supplier, 'amount' => $amount, 'spent_on' => today()->subDays($ago), 'created_by' => $ops->id]);
        }
        $invoice = $setup->invoice(ProjectPayment::where('project_id', $p->id)->where('name', 'Deposit')->first(), ['invoice_date' => today()->subDays(56)->toDateString(), 'due_date' => today()->subDays(49)->toDateString(), 'tax_rate' => 16], $finance);
        $invoice->payments()->create(['amount' => $invoice->total, 'method' => 'bank_transfer', 'reference' => 'DEMO-SETUP-1', 'paid_on' => today()->subDays(50), 'recorded_by' => $finance->id]);
        auth()->forgetUser();
    }

    /** Courses, a finished class, a programme under way and consultants' own study. Uses only what is already saved, so it can be run by itself. */
    public function training(): void
    {
        if (Course::exists()) {
            return;
        }
        $who = fn (string $email) => User::where('email', "$email@example.com")->firstOrFail();
        $ops = $who('operations');
        auth()->setUser($ops);
        $learning = app(Learning::class);
        // [title, audience, hours, other fields, topics [name, content, standard, practical], questions [question, options, right one]]
        $course = function (string $title, string $audience, float $hours, array $more, array $topics, array $questions, string $status = 'published') use ($ops) {
            $c = Course::create(['title' => $title, 'audience' => $audience, 'hours' => $hours, 'status' => $status, 'created_by' => $ops->id, ...$more]);
            foreach ($topics as $n => $t) {
                $c->topics()->create(['position' => $n + 1, 'name' => $t[0], 'content' => $t[1], 'standard' => $t[2], 'practical' => $t[3] ?? false]);
            }
            foreach ($questions as $n => $q) {
                $c->questions()->create(['position' => $n + 1, 'question' => $q[0], 'options' => $q[1], 'answer' => $q[2]]);
            }

            return $c->load('topics', 'questions');
        };
        Carbon::setTestNow(now()->subDays(75));
        $standards = $course('Working as a Salons Assured consultant', 'consultants', 6, ['required' => true, 'certificate_months' => 24, 'pass_mark' => 80,
            'summary' => 'How we work, so that every client gets the same quality from every consultant.', 'objectives' => "Follow the visit procedure from arrival to report.\nProtect client information.\nWrite a report the owner can act on.",
            'assignment' => 'Describe one visit you have carried out or watched. Say what you found, what you taught and what you recommended, using our report headings: Findings, Work done, Recommendations, Follow-up.'], [
                ['Vision, mission and values', 'Why the company exists and what clients can expect from everyone who represents it.', 'Can explain our purpose to a client in one minute.'],
                ['Professional conduct and ethics', 'Arriving on time, dress, respect for staff and clients, gifts, and never recruiting a client\'s staff for yourself.', 'Knows what to do when a client offers private work.'],
                ['Confidentiality and data protection', 'Client records stay in the system. No photographs of customers without consent.', 'Can say what may and may not leave the client\'s premises.'],
                ['How we teach', 'Explain, show, let them try, correct, and let them try again.', 'Shows a skill before asking anyone to do it.', true],
                ['Assessing staff', 'Mark each person before and after, against the written standard and not against each other.', 'Two trainers would give the same mark.', true],
                ['Reports', 'Sent within 24 hours of the visit, with findings, work done, recommendations and follow-up.', 'The owner knows what to do next after reading it.'],
            ], [
                ['When is a visit report due?', ['Within 24 hours of the visit', 'At the end of the month', 'When the client asks for it'], 0],
                ['A client\'s stylist asks you for a job at another salon. What do you do?', ['Pass their number to the other salon', 'Politely decline and tell your manager', 'Offer to help after the project ends'], 1],
                ['What do you measure staff against?', ['The best person in the team', 'Your own skill', 'The written standard for the topic'], 2],
                ['May you photograph a customer in the chair?', ['Yes, always', 'Only when the customer has agreed', 'Only from behind'], 1],
                ['What comes straight after you explain a skill?', ['The exam', 'Showing how it is done', 'Writing the report'], 1],
            ]);
        $shampoo = $course('Professional shampooing', 'technical', 6, ['certificate_months' => 24, 'pass_mark' => 75, 'min_attendance' => 80,
            'summary' => 'One way of shampooing for the whole team, from consultation to towel.', 'objectives' => "Ask the right questions before washing.\nChoose the product for the hair and scalp.\nGive every client the same comfortable wash.",
            'equipment' => 'Two basins with hot and cold water, neck rests, three shampoos (clarifying, moisturising, sensitive scalp), conditioner, clean towels, capes and gloves.',
            'trainer_guide' => "Before: watch each person wash one head without helping, and mark every topic.\nTeach: explain and show each topic at the basin. Let everyone do it twice on a model.\nAfter: watch one full wash each and mark again.\nReport: say who meets the standard, who does not, and what the owner must buy or fix."], [
                ['Client consultation', 'Ask about allergies, scalp problems, recent chemicals and how the client likes the pressure.', 'Asks all four questions before the water runs.', true],
                ['Product selection', 'Match the shampoo to the scalp first, then to the hair.', 'Can say why this product was chosen.', true],
                ['Water temperature', 'Test on your own wrist and ask the client before wetting the hair.', 'Warm, steady, and checked with the client.', true],
                ['Scalp massage', 'Fingertips and never nails, from the hairline to the nape, for at least three minutes.', 'Even pressure over the whole scalp.', true],
                ['Client comfort and hygiene', 'Neck supported, ears and clothes dry, clean towel for each client, basin cleaned after each wash.', 'The client is dry and the basin is ready for the next one.', true],
            ], [
                ['What do you check first when choosing a shampoo?', ['The price', 'The scalp', 'The length of the hair'], 1],
                ['How do you test the water?', ['On your own wrist, then ask the client', 'By looking at the steam', 'On the client\'s forehead'], 0],
                ['Which part of the hand massages the scalp?', ['The nails', 'The palm', 'The fingertips'], 2],
                ['When is the basin cleaned?', ['At closing time', 'After every client', 'When it looks dirty'], 1],
            ]);
        $managers = $course('Salon managers\' programme', 'managers', 24, ['pass_mark' => 70, 'min_attendance' => 75, 'summary' => 'Eight sessions that turn a senior member of staff into a manager who runs the business from numbers and standards.',
            'objectives' => "Open, run and close the business to a written standard.\nLead staff with fair, recorded targets.\nReport sales, stock and complaints to the owner every week.", 'equipment' => 'A laptop or phone, and last month\'s sales and stock records of your business.',
            'assignment' => 'Run one weekly staff meeting using our agenda. Send us the agenda, what was agreed, who is responsible for each point, and what you will check next week.'], [
                ['The manager\'s role', 'What an owner should be able to stop doing once you are in charge.', 'Has a written list of duties agreed with the owner.'],
                ['Opening and closing', 'Checklists for the start and end of every day.', 'Checklists are signed every day.', true],
                ['Customer care and complaints', 'Greeting, waiting times, and settling a complaint on the same day.', 'Every complaint is written down with its result.', true],
                ['Leading staff', 'Rotas, targets, praise and difficult conversations.', 'Holds a weekly meeting with notes.'],
                ['Cash and sales', 'Daily cash up, M-Pesa checks and the weekly sales report.', 'The till balances every evening.', true],
                ['Stock control', 'Counting, reordering and product use by service.', 'A monthly count with differences explained.', true],
                ['Selling well', 'Rebooking, retail and packages without pressure.', 'Knows the rebooking rate of the team.'],
                ['Reporting to the owner', 'One page every week: sales, staff, stock and problems.', 'The owner gets the report every Monday.'],
            ], [
                ['When should a complaint be settled?', ['On the same day where possible', 'At the monthly meeting', 'When the client returns'], 0],
                ['How often is the till balanced?', ['Every week', 'Every evening', 'When money is missing'], 1],
                ['What does the weekly report cover?', ['Sales only', 'Whatever the manager thinks matters', 'Sales, staff, stock and problems'], 2],
                ['A stylist misses their target twice. What comes first?', ['A private conversation with the numbers', 'A cut in pay', 'A message to the whole team'], 0],
            ]);
        $hygiene = $course('Hygiene, health and safety', 'technical', 4, ['certificate_months' => 12, 'pass_mark' => 80, 'summary' => 'What keeps clients and staff safe in any salon, barbershop or spa.', 'objectives' => "Clean and sterilise tools correctly.\nStore chemicals safely.\nAct quickly after a cut, burn or allergic reaction.", 'equipment' => 'Steriliser, disinfectant, gloves, first aid kit.'], [
            ['Cleaning and sterilising tools', 'Wash, disinfect, sterilise and store, in that order.', 'No tool goes from one client to the next without it.', true],
            ['Chemicals', 'Labels, storage, mixing and air.', 'Every bottle has a label.', true],
            ['When something goes wrong', 'Cuts, burns and allergic reactions: stop, treat, write it down.', 'Can find and use the first aid kit in one minute.', true],
        ], [
            ['What comes before disinfecting a tool?', ['Washing it', 'Drying it in the sun', 'Oiling it'], 0],
            ['Where do you write down an accident?', ['Nowhere, if it was small', 'In the accident book, every time', 'In a message to a friend'], 1],
            ['What must every bottle have?', ['A price', 'A pump', 'A label'], 2],
        ]);
        $course('Hair colouring: consistent results', 'technical', 12, ['certificate_months' => 24, 'pass_mark' => 75, 'summary' => 'For teams whose colour changes with whoever mixes it.', 'objectives' => 'Every colourist gets the same result from the same formula.'], [
            ['Consultation and skin test', 'History of the hair, and a skin test 48 hours before.', 'No colour without a recorded test.', true], ['Mixing and timing', 'Weigh, never guess, and use a timer.', 'Two people mix the same shade.', true], ['Colour records', 'Formula, time and result for each client.', 'A colleague can repeat the colour.', true],
        ], [], 'draft');

        // A finished class: shampooing for Amani's team, five weeks ago.
        $team = Consultant::where('status', 'active')->orderBy('id')->get();
        $right = fn (Course $c) => $c->questions->mapWithKeys(fn ($q) => [$q->id => $q->answer])->all();
        $amani = Client::where('name', 'Amani Hair Lounge')->firstOrFail();
        $t = Training::create(['course_id' => $shampoo->id, 'client_id' => $amani->id, 'trainer_id' => $team[0]->id, 'title' => 'Shampooing for the Amani team', 'mode' => 'on_site', 'place' => 'Amani Hair Lounge', 'created_by' => $ops->id]);
        $people = collect([['Achieng Odhiambo', 'Senior stylist'], ['Purity Kagendo', 'Stylist'], ['Salome Wangari', 'Salon assistant'], ['Mwende Musyoka', 'Salon assistant']])->map(fn ($p, $n) => $t->enrolments()->create(['course_id' => $shampoo->id, 'name' => $p[0], 'job_title' => $p[1], 'phone' => '+25471200030'.$n]));
        $topics = $shampoo->topics->pluck('id');
        $levels = fn (array $rows) => $people->mapWithKeys(fn ($p, $n) => [$p->id => $topics->combine($rows[$n])->all()])->all();
        $days = [[now()->addDays(38)->setTime(9, 0), $topics->take(3)], [now()->addDays(39)->setTime(9, 0), $topics->skip(3)->values()]];
        $sessions = collect($days)->map(fn ($d, $n) => $t->sessions()->create(['title' => ['Consultation, product and water', 'Massage, comfort and hygiene'][$n], 'starts_at' => $d[0], 'ends_at' => $d[0]->copy()->addHours(3), 'topic_ids' => $d[1]->all()]));
        Carbon::setTestNow($days[0][0]->copy()->addHours(3));
        $learning->mark($t, 'before', $levels([[3, 2, 3, 2, 3], [2, 2, 2, 2, 2], [1, 1, 2, 1, 2], [1, 1, 1, 2, 2]]));
        $learning->register($sessions[0], ['attendance' => $people->pluck('id')->mapWithKeys(fn ($id, $n) => [$id => $n === 3 ? 'late' : 'present'])->all(), 'taught_ids' => $days[0][1]->all(), 'notes' => 'The hot water at the second basin is not steady. The owner has been told.']);
        Carbon::setTestNow($days[1][0]->copy()->addHours(4));
        $learning->register($sessions[1], ['attendance' => $people->pluck('id')->mapWithKeys(fn ($id) => [$id => 'present'])->all(), 'taught_ids' => $days[1][1]->all(), 'notes' => null]);
        $learning->mark($t, 'after', $levels([[4, 4, 4, 4, 4], [3, 3, 4, 3, 3], [3, 3, 3, 4, 3], [3, 2, 3, 3, 3]]));
        $people[3]->update(['improve' => 'Choosing the product. Practise naming the scalp type before opening a bottle.']);
        foreach ($people as $p) {
            $learning->sit($p, $right($shampoo));
        }
        $learning->complete($t, ['report' => "Four people attended both sessions. Before the training only one of them asked about allergies, and nobody tested the water the same way.\nAfter it, three of the four meet the standard in every topic.", 'recommendations' => "Repair the mixer at the second basin.\nBuy a sensitive-scalp shampoo.\nCoach Mwende on product choice for two weeks, then ask us to mark again.", 'follow_up_on' => today()->addDays(30)->toDateString()], $ops);
        $learning->certify($t, $ops);
        $link = $t->links()->create(['client_contact_id' => $amani->contacts()->firstOrFail()->id]);
        $people[0]->checks()->create(['applying' => 5, 'note' => 'Now shows the others how to do the consultation.', 'client_contact_id' => $link->client_contact_id]);
        Carbon::setTestNow();

        // The managers' programme, three sessions in.
        $zuri = Client::where('name', 'Zuri Crown Salon')->firstOrFail();
        $t = Training::create(['course_id' => $managers->id, 'client_id' => $zuri->id, 'trainer_id' => $team[1]->id, 'title' => 'Managers\' programme for Zuri Crown', 'mode' => 'blended', 'place' => 'Zuri Crown Salon, Westlands, and online', 'created_by' => $ops->id]);
        $people = collect([['Beatrice Atieno', 'Branch manager'], ['Ken Mutiso', 'Assistant manager'], ['Sharon Jepkorir', 'Receptionist']])->map(fn ($p, $n) => $t->enrolments()->create(['course_id' => $managers->id, 'name' => $p[0], 'job_title' => $p[1], 'phone' => '+25471200040'.$n, 'email' => ['beatrice.atieno', 'ken.mutiso', 'sharon.jepkorir'][$n].'@example.com']));
        $sessions = $managers->topics->values()->map(fn ($x, $n) => $t->sessions()->create(['title' => 'Session '.($n + 1).': '.$x->name, 'starts_at' => today()->addDays(-19 + 7 * $n)->setTime(14, 0), 'ends_at' => today()->addDays(-19 + 7 * $n)->setTime(17, 0), 'topic_ids' => [$x->id]]));
        $learning->mark($t, 'before', $people->mapWithKeys(fn ($p, $n) => [$p->id => $managers->topics->mapWithKeys(fn ($x, $m) => [$x->id => [2, 1, 1][$n] + ($m % 3 === 0 ? 1 : 0)])->all()])->all());
        foreach ($sessions->take(3) as $n => $s) {
            $learning->register($s, ['attendance' => $people->pluck('id')->mapWithKeys(fn ($id, $m) => [$id => $n === 1 && $m === 2 ? 'absent' : 'present'])->all(), 'taught_ids' => $s->topic_ids, 'notes' => null]);
        }
        $learning->hand($people[0], "Agenda: last week's sales, rebooking, the Saturday rota, two complaints.\nAgreed: Ken calls clients who waited more than 20 minutes. Sharon writes every complaint in the book. I check the rota on Thursday.\nNext week I will check the complaints book and the number of rebookings.");
        $t->links()->create(['client_contact_id' => $zuri->contacts()->firstOrFail()->id]);

        // An open class, next week.
        $t = Training::create(['course_id' => $hygiene->id, 'trainer_id' => $team[2]->id, 'title' => 'Hygiene and safety open day', 'mode' => 'on_site', 'place' => 'Salons Assured training room, Nairobi', 'created_by' => $ops->id]);
        $t->sessions()->create(['title' => 'Hygiene and safety', 'starts_at' => today()->addDays(9)->setTime(9, 0), 'ends_at' => today()->addDays(9)->setTime(13, 0), 'topic_ids' => $hygiene->topics->pluck('id')->all()]);
        foreach ([['Nancy Chepkoech', 'Barber'], ['Hassan Juma', 'Massage therapist']] as $n => $p) {
            $t->enrolments()->create(['course_id' => $hygiene->id, 'name' => $p[0], 'job_title' => $p[1], 'phone' => '+25471200050'.$n]);
        }

        // Consultants: two certified, one waiting for feedback, one still to start.
        $learning->assign($standards, $team->take(4));
        $essay = "Findings: the front desk had no booking record for walk-in clients.\nWork done: I showed the receptionist how to write each arrival and we practised with six clients.\nRecommendations: one booking sheet for every client, kept at the desk.\nFollow-up: I will check the sheets in two weeks.";
        foreach ($standards->enrolments()->orderBy('id')->take(3)->get() as $n => $e) {
            $learning->sit($e, $right($standards));
            $learning->hand($e, $essay);
            if ($n < 2) {
                $learning->review($e, 'approved', 'Clear and complete. Well done.');
            }
        }
        auth()->forgetUser();
    }

    /** Referrers, points and follow-ups. Uses only what is already saved, so it can be run by itself. */
    public function clientCare(): void
    {
        if (Referrer::exists()) {
            return;
        }
        $who = fn (string $email) => User::where('email', "$email@example.com")->firstOrFail();
        [$crm, $director] = [$who('crm'), $who('director')];
        auth()->setUser($crm);
        $client = fn (string $name) => Client::where('name', $name)->firstOrFail();
        $make = fn (array $d) => Referrer::create($d + ['created_by' => $crm->id]);
        $partner = $make(['type' => 'partner', 'name' => 'Nyota Beauty Supplies', 'phone' => '+254722000601', 'email' => 'partners@example.com', 'notes' => 'Supplies products to salons in Nairobi and Kiambu.']);
        $kingsmen = $make(['type' => 'client', 'client_id' => $client('Kingsmen Barbershop')->id]);
        $grace = $make(['type' => 'consultant', 'consultant_id' => Consultant::where('status', 'active')->orderBy('id')->value('id')]);
        $make(['type' => 'ambassador', 'name' => 'Wairimu Styles', 'phone' => '+254722000602', 'email' => 'wairimu.styles@example.com', 'rate' => 7.5]);
        foreach (['Amani Hair Lounge' => $partner, 'Rift Glow Beauty Clinic' => $kingsmen, 'Belle Femme Salon' => $kingsmen, 'Bahari Beauty Bar' => $grace] as $name => $r) {
            $l = Lead::where('business_name', $name)->firstOrFail();
            $l->update(['referrer_id' => $r->id, 'referral_rate' => 5, 'referred_at' => $l->created_at, 'referral_recorded_by' => $crm->id, 'source' => 'referral']);
            if ($l->client_id) {
                Engagement::where('client_id', $l->client_id)->orderBy('id')->first()?->update(['lead_id' => $l->id]); // the reward follows the first agreement
            }
        }

        auth()->setUser($director);
        LoyaltySetting::current()->update(['points_on' => true]);
        foreach ([['20% off one training day', 'training', 300, 'One day for up to eight people. Book within six months.'], ['Free one-hour consultation', 'consultation', 150, 'By phone or online.'], ['Free hygiene check', 'other', 100, 'One visit with a written report.']] as [$name, $kind, $points, $text]) {
            LoyaltyBenefit::create(['name' => $name, 'kind' => $kind, 'points' => $points, 'description' => $text]);
        }
        $care = app(ClientCare::class);
        foreach (Payment::orderBy('id')->get() as $p) {
            $care->fromPayment($p);
        }
        $amani = $client('Amani Hair Lounge');
        if ($care->balance($amani->id) >= 150) {
            $care->redeem($amani, LoyaltyBenefit::where('points', 150)->first(), 'Used for the plan of the second floor', $director);
        }

        auth()->setUser($crm);
        $plan = fn (string $name, string $reason, int $days, string $note) => ClientFollowup::create(['client_id' => $client($name)->id, 'reason' => $reason, 'note' => $note, 'due_on' => today()->addDays($days), 'assigned_to' => $crm->id, 'created_by' => $crm->id]);
        $plan('Pwani Spa and Wellness', 'service', 3, 'Their team finished the client experience programme. Offer management coaching.');
        $care->finish($plan('Kingsmen Barbershop', 'referral', -2, 'They were happy with the new barbers. Ask who else is hiring.'), ['outcome' => 'interested', 'type' => 'call', 'result' => 'Will introduce us to two barbershop owners in Thika.'], $crm);
        auth()->forgetUser();
    }

    /** Quotations at every stage. Uses only what is already saved, so it can be run by itself. */
    /** Two marketing accounts, placements and the first announced reports. Can be run by itself. */
    public function marketing(): void
    {
        if (MarketingAccount::exists()) {
            return;
        }
        $director = User::where('email', 'director@example.com')->firstOrFail();
        $kevin = Consultant::where('title', 'like', 'Digital Marketing%')->where('status', 'active')->firstOrFail();
        $team = User::firstOrCreate(['email' => 'marketing@example.com'], ['name' => 'Zawadi Mutua', 'password' => config('sak.demo_password'), 'role_id' => Role::where('key', 'digital_marketing')->firstOrFail()->id, 'department_id' => Department::firstOrCreate(['name' => 'Digital Marketing'])->id, 'reports_to' => $director->id]);
        auth()->setUser($director);
        $client = fn (string $name) => Client::where('name', $name)->firstOrFail();
        $lulu = $client('Lulu Nail Studio');
        $start = now()->startOfWeek()->subWeeks(5);
        $a = MarketingAccount::create(['name' => 'Lulu Nail Studio social media', 'client_id' => $lulu->id, 'consultant_id' => $kevin->id, 'starts_on' => $start, 'channels' => ['instagram', 'tiktok', 'google_business'], 'client_approves' => true, 'monthly_ad_budget' => 20000, 'created_by' => $director->id,
            'brand' => "Clean pastel look and strong nail art. Photos are dark and captions give no price or way to book.", 'audience' => 'Women aged 22 to 40 who work in Westlands and Kilimani and book after work.', 'strategy' => "Show finished sets in daylight, with the price and a booking link.\nAnswer every message within one hour while open.\nTurn regular clients into Google reviews."]);
        foreach ([['instagram', 'post', 1, 'day'], ['instagram', 'story', 5, 'day'], ['tiktok', 'video', 3, 'week'], ['google_business', 'profile_update', 1, 'week']] as [$channel, $kind, $quantity, $per]) {
            $a->quotas()->create(compact('channel', 'kind', 'quantity', 'per'));
        }
        $festive = $a->campaigns()->create(['name' => 'Festive nail sets', 'objective' => 'Fill weekday mornings in December', 'audience' => 'Past clients and women near Westlands', 'starts_on' => now()->subWeeks(3), 'ends_on' => now()->addWeek(), 'budget' => 15000]);
        $contact = $lulu->contacts()->whereNull('erased_at')->orderByDesc('is_primary')->first();
        $titles = ['Chrome set in daylight', 'How to make gel last', 'Before and after: bridal nails', 'Meet our technician', 'Weekday morning offer', 'Nail care in dry weather', 'Set of the week'];
        for ($d = -7; $d <= 4; $d++) {
            $day = now()->startOfDay()->addDays($d);
            foreach ([['instagram', 'post', 1, 11, $titles[($d + 7) % 7]], ['instagram', 'story', 5, 9, 'Stories from the studio'], ...($day->dayOfWeek % 3 === 1 ? [['tiktok', 'video', 1, 17, 'Nail art in 20 seconds']] : [])] as [$channel, $kind, $n, $hour, $title]) {
                $at = $day->copy()->setTime($hour, 0);
                $done = $d < 0 && ! ($d === -1 && $kind === 'post');
                $status = $done ? 'published' : ($d <= 1 ? 'approved' : ($d <= 3 ? 'waiting' : 'draft'));
                $a->items()->create(['channel' => $channel, 'kind' => $kind, 'title' => $title, 'caption' => $kind === 'story' ? 'Behind the scenes, prices and free slots for today.' : "$title. Book on the link in our profile or call the studio.", 'topic' => $kind === 'story' ? 'behind_scenes' : 'promotional', 'campaign_id' => $title === 'Weekday morning offer' ? $festive->id : null, 'planned_at' => $at, 'quantity' => $n,
                    'status' => $status, 'created_by' => $kevin->user_id, 'submitted_by' => $status === 'draft' ? null : $kevin->user_id]
                    + (in_array($status, ['published', 'approved'], true) ? ['client_contact_id' => $contact?->id, 'decided_at' => $at->copy()->subDays(2)] : [])
                    + ($done ? ['published_at' => $at, 'published_quantity' => $kind === 'story' && $d === -3 ? 3 : $n, 'published_by' => $kevin->user_id, 'url' => 'https://example.com/lulu/'.$at->format('Ymd').$kind] : []));
            }
        }
        for ($w = 0; $w < 5; $w++) {
            $from = $start->copy()->addWeeks($w);
            $a->results()->create(['channel' => 'instagram', 'starts_on' => $from, 'ends_on' => $from->copy()->addDays(6), 'reach' => 8200 + 1450 * $w, 'engagement' => 410 + 95 * $w, 'followers' => 3120 + 84 * $w, 'leads' => 9 + 3 * $w, 'bookings' => 4 + 2 * $w, 'created_by' => $kevin->user_id]);
            $a->results()->create(['channel' => 'google_business', 'starts_on' => $from, 'ends_on' => $from->copy()->addDays(6), 'reach' => 900 + 60 * $w, 'website_visits' => 70 + 9 * $w, 'reviews' => 1 + $w % 3, 'review_score' => 4.4 + $w / 20, 'created_by' => $kevin->user_id]);
        }
        $a->results()->create(['campaign_id' => $festive->id, 'channel' => 'instagram', 'starts_on' => now()->subWeeks(3), 'ends_on' => now()->subDays(2), 'reach' => 21400, 'leads' => 26, 'bookings' => 15, 'ad_spend' => 9800, 'ad_income' => 43500, 'created_by' => $kevin->user_id]);

        $own = MarketingAccount::create(['name' => 'Salons Assured', 'user_id' => $team->id, 'starts_on' => $start, 'channels' => ['linkedin', 'facebook', 'google_search'], 'created_by' => $director->id, 'audience' => 'Owners of salons, spas and barbershops in Nairobi, Kiambu and Mombasa.', 'strategy' => 'Teach one thing every week from real work with clients, and invite owners to a free assessment.']);
        $own->quotas()->create(['channel' => 'linkedin', 'kind' => 'post', 'quantity' => 3, 'per' => 'week']);
        $own->items()->create(['channel' => 'linkedin', 'kind' => 'post', 'topic' => 'educational', 'title' => 'Five numbers every salon owner should know', 'caption' => 'Do you know what each chair earns you in a day?', 'planned_at' => now()->addDays(2)->setTime(9, 0), 'status' => 'waiting', 'submitted_by' => $team->id, 'created_by' => $team->id]);

        foreach ([['Kingsmen Barbershop', 'Faith Wanjala', 'Barber', 20, null], ['Amani Hair Lounge', 'Joyce Atieno', 'Senior hairdresser', 48, null], ['Amani Hair Lounge', 'Brenda Chebet', 'Receptionist', 75, 12], ['Lulu Nail Studio', 'Mary Nduta', 'Nail technician', 9, null]] as [$name, $person, $job, $ago, $left]) {
            Placement::create(['client_id' => $client($name)->id, 'name' => $person, 'phone' => '+2547220007'.sprintf('%02d', $ago), 'job_title' => $job, 'started_on' => now()->subDays($ago), 'left_on' => $left ? now()->subDays($left) : null, 'created_by' => $director->id]);
        }
        app(Reports::class)->announce();
    }

    public function quotations(): void
    {
        if (Quotation::exists()) {
            return;
        }
        $who = fn (string $email) => User::where('email', "$email@example.com")->firstOrFail();
        [$crm, $director, $finance] = [$who('crm'), $who('director'), $who('finance')];
        $service = app(Quotations::class);
        $clients = Client::whereHas('contacts', fn ($c) => $c->whereNotNull('email'))->whereNotIn('status', Client::PROSPECT)->orderBy('id')->take(4)->get();
        $leads = Lead::whereNull('client_id')->whereNotIn('stage', ['won', 'lost'])->orderByDesc('id')->take(3)->get();
        $terms = "Prices are in Kenya shillings.\nThe balance is due within 14 days of the last visit.\nTravel outside the county is charged at cost.";
        $plans = [
            [$clients[0] ?? null, 'Front desk and customer care training', [['Training day at the salon', 2, 45000], ['Workbook for each person', 12, 850]], 0, 'invoiced'],
            [$clients[1] ?? null, 'Operating procedures for two branches', [['Review of current work', 1, 60000], ['Written procedures', 1, 140000], ['Coaching visit', 4, 18000]], 12000, 'sent'],
            [$clients[2] ?? null, 'Monthly support, six months', [['Support month', 6, 38000]], 18000, 'declined'],
            [$clients[3] ?? null, 'Stock control set-up', [['Set-up and stock count', 1, 75000], ['Staff training half day', 1, 22000]], 0, 'pending'],
            [$leads[0] ?? null, 'Business health check', [['On-site assessment', 1, 35000], ['Report and action plan', 1, 20000]], 0, 'changes'],
            [$leads[1] ?? null, 'New spa opening plan', [['Layout and service menu', 1, 90000], ['Recruitment support', 1, 65000], ['Opening week support', 5, 15000]], 10000, 'sent'],
            [$leads[2] ?? null, 'Team training package', [['Training day', 3, 42000]], 0, 'draft'],
        ];
        foreach ($plans as $i => [$for, $title, $items, $discount, $stage]) {
            if (! $for) {
                continue;
            }
            auth()->setUser($crm);
            $q = $service->save(null, ($for instanceof Lead ? ['lead_id' => $for->id] : ['client_id' => $for->id, 'client_contact_id' => $for->contacts()->whereNotNull('email')->orderByDesc('is_primary')->value('id')]) + [
                'service_category_id' => $for->service_category_id ?? ServiceCategory::orderBy('id')->skip($i % 3)->value('id'), 'title' => $title, 'scope' => "We will come to your premises, work with your team and leave you with written notes.\nYou will have one named consultant throughout.", 'terms' => $terms,
                'valid_until' => today()->addDays(3 + $i * 4)->toDateString(), 'tax_rate' => 16, 'discount' => $discount, 'deposit_percent' => 50,
                'items' => array_map(fn ($x) => ['description' => $x[0], 'quantity' => $x[1], 'unit_price' => $x[2]], $items)], $crm);
            if ($stage === 'draft') {
                continue;
            }
            $service->submit($q);
            if ($stage === 'pending') {
                continue;
            }
            auth()->setUser($director);
            $service->decide($q, true, null, $director);
            auth()->setUser($crm);
            $service->send($q, false);
            $name = $q->recipient()['name'];
            match ($stage) {
                'changes' => $service->answer($q, 'changes_requested', $name, 'Can the report be ready within two weeks?', 'link'),
                'declined' => $service->answer($q, 'declined', $name, 'The budget is not there this year.', 'phone', $crm),
                'invoiced' => $service->answer($q, 'accepted', $name, null, 'link'),
                default => null,
            };
            if ($stage === 'invoiced') {
                $service->engagement($q, $crm);
                $service->invoice($q, 50, today()->toDateString(), today()->addDays(7)->toDateString(), $finance);
            }
        }
        auth()->forgetUser();
    }

    /** Employees with three months of payroll at different stages. Uses only what is already saved, so it can be run by itself. */
    public function payroll(): void
    {
        if (Employee::exists()) {
            return;
        }
        $who = fn (string $email) => User::where('email', "$email@example.com")->firstOrFail();
        [$finance, $director] = [$who('finance'), $who('director')];
        PayrollRate::query()->update(['confirmed_by' => $finance->id, 'confirmed_at' => now()]); // demo only: a real accountant has not looked at these
        $start = now()->startOfYear()->toDateString();
        foreach ([['director', 'Managing Director', 220000], ['crm', 'Business Development Officer', 95000], ['operations', 'Operations Manager', 110000], ['operations2', 'Training Coordinator', 85000], ['finance', 'Accountant', 120000], [null, 'Office Assistant', 32000]] as $i => [$key, $job, $salary]) {
            $u = $key ? $who($key) : null;
            $e = Employee::create(['user_id' => $u?->id, 'name' => $u?->name ?? 'Daniel Mutiso', 'email' => $u?->email, 'job_title' => $job, 'basic_salary' => $salary, 'starts_on' => $start, 'pay_method' => $i ? 'mpesa' : 'bank_transfer', 'pay_account' => $i ? '07000002'.sprintf('%02d', $i) : 'Demo Bank 0000000001',
                'kra_pin' => sprintf('A%09dY', $i + 1), 'nssf_no' => sprintf('90000%04d', $i + 1), 'shif_no' => $key ? sprintf('SHA%06d', $i + 1) : null, 'national_id' => sprintf('900000%02d', $i + 1), 'insurance_premium' => $i ? 0 : 12000]);
            foreach ([[['allowance', 'House allowance', 40000], ['pension', 'Pension fund', 10000]], [['allowance', 'Transport allowance', 8000]], [['third_party', 'SACCO savings', 5000]], [], [], [['advance', 'Salary advance', 3000]]][$i] as [$kind, $name, $amount]) {
                $e->items()->create(compact('kind', 'name', 'amount') + ['from_month' => substr($start, 0, 7), 'created_by' => $finance->id]);
            }
        }
        $payroll = app(Payroll::class);
        for ($n = 3; $n >= 1; $n--) {
            $month = now()->startOfMonth()->subMonths($n);
            if ($month->format('Y-m') < PayrollRate::min('starts_month')) {
                continue;
            }
            $on = $month->copy()->endOfMonth()->startOfDay();
            $run = $payroll->prepare($month, $on, $finance);
            $payroll->approve($run->fresh(), $director);
            $payroll->record($run->fresh(), ['paid_on' => $on->toDateString(), 'reference' => 'DEMOSALARY'.$run->id], $finance);
            if ($n > 1) {
                $payroll->remit($run->fresh(), ['kinds' => $payroll->due($run)->keys()->all(), 'paid_on' => $run->due_on->toDateString(), 'reference' => 'DEMOPAYE'.$run->id], $finance);
            }
        }
    }

    /** Agreements, earnings, payments, tax and expenses at different stages. Uses only what is already saved, so it can be run by itself. */
    public function pay(): void
    {
        if (PayAgreement::exists() || Payout::exists()) {
            return;
        }
        $who = fn (string $role) => User::whereHas('role', fn ($r) => $r->where('key', $role))->orderBy('id')->first();
        [$finance, $director, $sales] = [$who('finance'), $who('management'), $who('business_development')];
        $pay = app(Pay::class);
        TaxCategory::query()->update(['confirmed_by' => $finance->id, 'confirmed_at' => now()]); // demo only: a real accountant has not looked at these
        $category = TaxCategory::orderBy('id')->value('id');
        $people = Consultant::where('status', 'active')->orderBy('id')->get();
        $year = now()->startOfYear()->toDateString();
        foreach ($people as $i => $c) {
            $last = $i === $people->count() - 1; // one person is left incomplete, to show the reminders
            $c->update($last ? [] : ['kra_pin' => sprintf('A%09dZ', $i + 1), 'tax_category_id' => $category, 'tax_residency' => 'resident', 'engagement_type' => ['consultancy', 'management', 'training', 'consultancy'][$i % 4],
                'pay_method' => 'mpesa', 'pay_account' => '07000001'.sprintf('%02d', $i + 1), 'tax_certificate_expires_on' => today()->addDays($i === 1 ? 20 : 200)]);
            PayAgreement::create(['consultant_id' => $c->id, 'kind' => 'delivery', 'rate' => [30, 35, 30, 25, 30][$i % 5], 'payable_when' => $i === 2 ? 'client_paid' : 'approved', 'starts_on' => $year, 'status' => $last ? 'pending' : 'approved', 'created_by' => $finance->id]
                + ($last ? [] : ['decided_by' => $director->id, 'decided_at' => now()]));
        }
        $approved = ['starts_on' => $year, 'status' => 'approved', 'created_by' => $finance->id, 'decided_by' => $director->id, 'decided_at' => now()];
        PayAgreement::create(['consultant_id' => $people[0]->id, 'kind' => 'retainer', 'amount' => 25000] + $approved);
        PayAgreement::create(['consultant_id' => $people[0]->id, 'kind' => 'transport', 'amount' => 4000] + $approved);
        PayAgreement::create(['user_id' => $sales->id, 'kind' => 'acquisition', 'rate' => 5] + $approved);

        // Three months of retainers, paid the month after, with the oldest tax already sent to KRA.
        for ($n = 3; $n >= 1; $n--) {
            $month = now()->startOfMonth()->subMonths($n);
            $pay->monthly($month);
            $rows = Earning::where('period', $month->format('Y-m'))->get();
            $rows->each(fn ($e) => $e->update(['status' => 'approved', 'decided_by' => $finance->id, 'decided_at' => now()]));
            $on = $month->copy()->addMonth()->day(5);
            if ($on->isFuture()) {
                continue;
            }
            $p = $pay->prepare($people[0]->id, $on, $rows->modelKeys(), $finance);
            $p->update(['status' => 'approved', 'approved_by' => $director->id, 'approved_at' => $on]);
            $pay->record($p->fresh(['consultant', 'taxCategory']), ['paid_on' => $on->toDateString(), 'method' => 'mpesa', 'reference' => 'DEMOPAY'.$p->id], $finance);
            if ($n > 1) {
                $t = TaxRemittance::create(['amount' => $p->tax, 'paid_on' => $on->copy()->addWeekdays(2)->toDateString(), 'reference' => 'DEMOPRN'.$p->id, 'recorded_by' => $finance->id]);
                $p->update(['tax_remittance_id' => $t->id, 'certificate_no' => $n === 3 ? 'DEMOWHT'.$p->id : null]);
            }
        }
        // Fees from the demo visits, whose work was worth KES 26,000 each.
        foreach (Visit::whereIn('status', ['validated', 'reconciled'])->whereDoesntHave('earning')->get() as $v) {
            $v->update(['work_value' => 26000]);
            $pay->fromVisit($v->refresh())?->update($v->status === 'reconciled' ? ['status' => 'approved', 'decided_by' => $finance->id, 'decided_at' => now()] : []);
        }
        foreach (Payment::whereYear('paid_on', now()->year)->orderBy('id')->get() as $p) {
            $pay->fromPayment($p)?->update($p->paid_on->lt(now()->subMonths(2)) ? ['status' => 'paid', 'settled_on' => $p->paid_on->copy()->endOfMonth()->toDateString(), 'payroll_reference' => 'Salary '.$p->paid_on->format('F Y')] : []);
        }
        $client = Project::where('status', 'in_progress')->orderBy('id')->first();
        foreach ([['rent', 'Office rent', 45000, 24], ['marketing', 'Instagram and Facebook adverts', 18000, 18], ['software', 'Accounting and email subscriptions', 6500, 12]] as [$category, $description, $amount, $ago]) {
            for ($n = 0; $n < 3; $n++) {
                Expense::create(compact('category', 'description', 'amount') + ['spent_on' => now()->subDays($ago)->subMonthsNoOverflow($n)->toDateString(), 'method' => 'bank_transfer', 'created_by' => $finance->id, 'status' => 'approved', 'decided_by' => $director->id, 'decided_at' => now()]);
            }
        }
        Expense::create(['category' => 'transport', 'description' => 'Flight and hotel for site week', 'amount' => 38000, 'spent_on' => now()->subDays(9)->toDateString(), 'method' => 'card', 'client_id' => $client?->client_id, 'project_id' => $client?->id, 'created_by' => $finance->id, 'status' => 'approved', 'decided_by' => $director->id, 'decided_at' => now()]);
        Expense::create(['category' => 'equipment', 'description' => 'Training mannequins', 'amount' => 27500, 'spent_on' => now()->subDays(2)->toDateString(), 'created_by' => $finance->id]);
    }

    /** Two weeks of visits at every stage, a support package and a complaint. Uses only what is already saved, so it can be run by itself. */
    public function visits(): void
    {
        if (Visit::exists()) {
            return;
        }
        $ops = User::whereHas('role', fn ($r) => $r->where('key', 'operations'))->orderBy('id')->value('id');
        $finance = User::whereHas('role', fn ($r) => $r->where('key', 'finance'))->value('id');
        $projects = Project::whereIn('status', Project::OPEN)->whereHas('assignments')->with('client.contacts', 'assignments')->orderBy('id')->take(3)->get();
        $towns = ['Kisumu' => [-0.0917, 34.7680], 'Uasin Gishu' => [0.5143, 35.2698], 'Nakuru' => [-0.3031, 36.0800], 'Mombasa' => [-4.0435, 39.6682]];
        foreach ($projects as $p) {
            [$latitude, $longitude] = $towns[$p->client->county] ?? [-1.2864, 36.8172];
            $p->client->update(compact('latitude', 'longitude'));
        }
        $last = $projects->last();
        $package = SupportPackage::create(['client_id' => $last->client_id, 'project_id' => $last->id, 'consultant_id' => $last->assignments->first()->consultant_id, 'name' => 'Monthly management support',
            'starts_on' => now()->startOfMonth(), 'ends_on' => now()->endOfMonth()]);
        $item = $package->items()->create(['kind' => 'management_visit', 'quantity' => 8]);
        $package->items()->create(['kind' => 'coaching', 'quantity' => 3]);
        $package->items()->create(['kind' => 'document', 'quantity' => 12]);

        $topics = ['Customer care and upselling', 'Management visit', 'Shampooing masterclass', 'Front desk and booking system', 'Stock control coaching', 'Managers training'];
        $monday = now()->startOfWeek();
        foreach ([
            // days from this Monday, hour, project, status
            [-13, 9, 2, 'reconciled'], [-11, 14, 2, 'reconciled'], [-6, 10, 2, 'validated'], [-5, 9, 0, 'reconciled'], [-4, 14, 1, 'approved'], [-3, 10, 2, 'missed'], [-2, 9, 0, 'verified'], [-1, 11, 1, 'submitted'],
            [7, 9, 0, 'confirmed'], [7, 14, 1, 'awaiting_client'], [8, 10, 2, 'confirmed'], [9, 9, 1, 'reschedule_requested'], [10, 11, 0, 'draft'], [11, 9, 2, 'draft'],
        ] as $n => [$days, $hour, $which, $status]) {
            $p = $projects[min($which, $projects->count() - 1)];
            $start = $monday->copy()->addDays($days)->setTime($hour, 0);
            $end = $start->copy()->addHours(2);
            $who = $p->client->contacts->first();
            $stage = array_search($status, ['report_due', 'submitted', 'verified', 'approved', 'validated', 'reconciled'], true);
            $at = fn (int $step, $value) => $stage !== false && $stage >= $step ? $value : null;
            $v = Visit::create(['client_id' => $p->client_id, 'project_id' => $p->id, 'consultant_id' => $p->assignments[$n % $p->assignments->count()]->consultant_id, 'package_item_id' => $p->is($last) && $start->isSameMonth(now()) ? $item->id : null,
                'created_by' => $ops, 'status' => $status, 'title' => $p->is($last) ? 'Management visit' : $topics[$n % 6], 'details' => 'Practical session with the whole team, then a review with the manager.', 'expected' => 'A trained team and a written action list.',
                'starts_at' => $start, 'ends_at' => $end, 'report_due_at' => $end->copy()->addDay(), 'consultant_fee' => 8000, 'published_at' => $status === 'draft' ? null : $start->copy()->subDays(4), 'created_at' => now()->min($start->copy()->subDays(5)),
                'confirmed_at' => $stage !== false || in_array($status, ['confirmed', 'missed'], true) ? $start->copy()->subDays(3) : null, 'answered_at' => in_array($status, ['draft', 'awaiting_client'], true) ? null : now()->min($start->copy()->subDays(3)),
                'answer_contact_id' => in_array($status, ['draft', 'awaiting_client'], true) ? null : $who?->id, 'answer_note' => $status === 'reschedule_requested' ? 'We have a bridal party that morning. Could you come after 2 pm?' : null,
                'checked_in_at' => $at(0, $start->copy()->addMinutes($n % 3 ? 4 : 22)), 'check_in_distance' => $at(0, 35), 'checked_out_at' => $at(0, $end), 'check_out_distance' => $at(0, 40),
                'activities' => $at(1, 'Trained six staff, observed them with clients and agreed an action list with the manager.'), 'topics' => $at(1, 'Greeting, consultation, recommending add-on services'), 'attendees' => $at(1, 6),
                'recommendations' => $at(1, 'Practise the consultation script every morning for two weeks.'), 'challenges' => $at(1, 'Two staff arrived late.'), 'reported_at' => $at(1, $end->copy()->addHours(3)),
                'verified_by' => $at(2, $ops), 'verified_at' => $at(2, $end->copy()->addHours(5)), 'client_decision' => $at(3, $n === 4 ? 'partial' : 'approved'), 'decided_at' => $at(3, $end->copy()->addHours(20)), 'decision_contact_id' => $at(3, $who?->id),
                'client_rating' => $at(3, $n === 4 ? 3 : 5), 'client_comment' => $at(3, $n === 4 ? 'The booking system part was not covered.' : 'Very practical.'), 'approved_fee' => $at(4, 8000), 'validated_by' => $at(4, $ops), 'validated_at' => $at(4, $end->copy()->addDays(1)),
                'reconciled_by' => $at(5, $finance), 'reconciled_at' => $at(5, $end->copy()->addDays(2))]);
            if ($status !== 'draft') {
                foreach ($p->client->contacts as $contact) {
                    $v->invites()->create(['client_contact_id' => $contact->id, 'email_status' => 'logged']);
                }
            }
            if ($status === 'missed') {
                Complaint::create(['client_id' => $p->client_id, 'visit_id' => $v->id, 'consultant_id' => $v->consultant_id, 'client_contact_id' => $who?->id, 'kind' => 'scheduling', 'details' => 'We closed the salon for the visit and nobody came.', 'assigned_to' => $ops]);
            }
        }
    }

    /** Mapped businesses that are not clients yet, and where consultants can travel. Uses only what is already saved, so it can be run by itself. */
    public function national(): void
    {
        $tiers = BusinessTier::pluck('id', 'name');
        foreach ([
            ['Gusii Crown Salon', 'salon', 'Kisii', 'Kisii Town', 6, 1, 'mid_range', 'Tier 4', 'Front desk and customer care'], ['Kisii Kings Barbers', 'barbershop', 'Kisii', 'Suneka', 3, 1, 'budget', 'Tier 5', 'Managers training'],
            ['Nyanchwa Spa', 'spa', 'Kisii', 'Kisii Town', 9, 1, 'premium', null, 'Advanced facials'], ['Lakeview Hair Studio', 'salon', 'Nakuru', 'Naivasha', 11, 2, 'mid_range', 'Tier 3', 'Shampooing and hair colouring'],
            ['Menengai Grooming', 'barbershop', 'Nakuru', 'Nakuru Town', 5, 1, 'mid_range', 'Tier 4', 'Managers training'], ['Mt Kenya Beauty Hub', 'beauty_clinic', 'Nyeri', 'Nyeri Town', 8, 1, 'premium', 'Tier 3', null],
            ['Meru Style House', 'salon', 'Meru', 'Makutano', 7, 1, 'mid_range', null, 'Team and staff retention'], ['Kakamega Nails and Beauty', 'nail_studio', 'Kakamega', 'Kakamega Town', 4, 1, 'budget', 'Tier 5', 'Nail technology'],
            ['Machakos Mane Salon', 'salon', 'Machakos', 'Machakos Town', 10, 2, 'mid_range', 'Tier 3', null], ['Diani Sands Spa', 'spa', 'Kwale', 'Diani', 22, 1, 'luxury', 'Tier 2', 'Massage therapy'],
        ] as $i => [$name, $category, $county, $town, $employees, $branches, $price_level, $tier, $training_needs]) {
            if (Client::where('name', $name)->exists()) {
                continue;
            }
            $c = Client::create(compact('name', 'category', 'county', 'town', 'employees', 'branches', 'price_level', 'training_needs')
                + ['status' => 'prospect', 'tier_id' => $tiers[$tier] ?? null, 'referral_source' => 'field_visit', 'operating_model' => ['commission', 'employed_staff', 'chair_rental'][$i % 3]]);
            $c->contacts()->create(['name' => 'Name not known yet', 'phone' => '+254722000'.(101 + $i), 'is_primary' => true]);
        }
        foreach (['Grace Njeri' => ['Nairobi', 'Kiambu', 'Machakos'], 'Aisha Abdi' => ['Mombasa', 'Kwale', 'Kilifi'], 'Kevin Ouma' => ['Kisumu', 'Kisii', 'Kakamega'], 'Lydia Chebet' => ['Uasin Gishu', 'Nakuru']] as $name => $counties) {
            Consultant::where('name', $name)->first()?->update(['counties_served' => $counties, 'expected_fee' => 12000, 'fee_unit' => 'day']);
        }
    }

    private function targets(): void
    {
        $this->at(300);
        foreach ([[null, 3000000], [$this->users['crm']->id, 2500000]] as [$user, $amount]) {
            SalesTarget::create(['year' => $this->now->year, 'user_id' => $user, 'amount' => $amount, 'set_by' => $this->users['director']->id]);
        }
    }

    private function at(int $daysAgo): void
    {
        Carbon::setTestNow($this->now->copy()->subDays($daysAgo)->setTime(10, mt_rand(0, 59)));
    }

    private function people(): void
    {
        foreach ([
            ['admin', 'Wanjiru Kamau', 'super_admin', 'Management'], ['director', 'Samuel Otieno', 'management', 'Management'],
            ['crm', 'Faith Mutua', 'business_development', 'Business Development'], ['operations', 'Brian Kiprop', 'operations', 'Operations'],
            ['operations2', 'Halima Yusuf', 'operations', 'Training'], ['finance', 'Mercy Achieng', 'finance', 'Finance'],
        ] as [$key, $name, $role, $department]) {
            $this->users[$key] = $this->user($name, "$key@example.com", $role, $department);
        }
        foreach (['crm' => 'director', 'operations' => 'director', 'operations2' => 'operations', 'finance' => 'director'] as $key => $boss) {
            $this->users[$key]->update(['reports_to' => $this->users[$boss]->id]);
        }
    }

    private function user(string $name, string $email, string $role, ?string $department = null): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => config('sak.demo_password'),
            'role_id' => Role::where('key', $role)->value('id'), 'department_id' => Department::where('name', $department)->value('id')]);
    }

    private function consultants(): array
    {
        $flow = app(Onboarding::class);
        $out = [];
        $rows = [
            ['Grace Njeri', 'Salon Operations Consultant', ['Salon Operations', 'Business Systems'], 9, 'Nairobi', 'active'],
            ['Peter Mwangi', 'Finance and Accounts Consultant', ['Finance', 'Business Management'], 12, 'Kiambu', 'active'],
            ['Aisha Abdi', 'Client Experience Trainer', ['Training', 'Customer Experience'], 7, 'Mombasa', 'active'],
            ['Kevin Ouma', 'Digital Marketing Consultant', ['Digital Marketing', 'Marketing'], 6, 'Kisumu', 'active'],
            ['Lydia Chebet', 'Human Resource Consultant', ['Human Resource Management', 'Recruitment'], 10, 'Uasin Gishu', 'active'],
            ['Dennis Kariuki', 'Business Development Consultant', ['Business Development', 'Strategic Planning'], 8, 'Nakuru', 'evaluation'],
            ['Joyce Atieno', 'Hair and Beauty Technical Trainer', ['Training', 'Salon Operations'], 14, 'Nairobi', 'documents'],
            ['Collins Barasa', 'Operations Manager', ['Business Management'], 5, 'Kakamega', 'application'],
        ];
        foreach ($rows as $i => [$name, $title, $skills, $years, $county, $upTo]) {
            $active = $upTo === 'active';
            $this->at($active ? 320 - $i * 6 : 30 - $i * 3);
            $email = strtolower(explode(' ', $name)[0]).'@example.com';
            $c = Consultant::create(['name' => $name, 'email' => $email, 'phone' => '+254700000'.(101 + $i), 'title' => $title, 'county' => $county,
                'years_experience' => $years, 'qualifications' => 'Bachelor of Commerce', 'national_id' => '0000000'.($i + 1),
                'status' => $active ? 'active' : 'applicant', 'availability' => $active ? 'available' : 'unavailable']);
            $c->specialisations()->sync(Specialisation::whereIn('name', $skills)->pluck('id'));
            $flow->start($c);
            foreach (array_keys(Onboarding::CONSULTANT) as $step) {
                if (in_array($step, ['documents'], true)) {
                    $this->file('Curriculum vitae', 'cv', ['consultant_id' => $c->id, 'owner_type' => 'consultant', 'owner_id' => $c->id], "$name\n$title");
                }
                if ($step === 'evaluation' || $step === 'interview') {
                    $c->interviews()->updateOrCreate([], ['scheduled_at' => now()->addDays(2), 'channel' => 'video', 'interviewer_id' => $this->users['operations']->id]
                        + ($step === 'evaluation' ? ['score' => 8, 'evaluation' => 'Clear examples of hands-on salon work and good references.', 'recommendation' => 'hire'] : []));
                }
                if ($step === 'contract') {
                    $this->file('Consultant agreement', 'consultant_agreement', ['consultant_id' => $c->id, 'owner_type' => 'consultant', 'owner_id' => $c->id,
                        'expires_at' => $this->now->copy()->addDays(20 + $i * 60)], "Consultant agreement for $name");
                }
                $flow->complete($c, $step);
                if ($step === $upTo) {
                    break;
                }
            }
            if ($active) {
                $c->update(['user_id' => $this->user($name, $email, 'consultant')->id]);
                $out[] = $c;
            }
        }

        return $out;
    }

    private function file(string $title, string $category, array $links, string $body): Document
    {
        $doc = Document::create(compact('title', 'category') + $links + ['created_by' => $this->users['operations']->id]);
        $bytes = Pdf::loadHTML('<div style="font-family: DejaVu Sans"><h2>'.e($title).'</h2><p>'.nl2br(e($body)).'</p><p>Demonstration document.</p></div>')->output();
        $path = 'documents/demo/'.$doc->id.'.pdf';
        Storage::disk('local')->put($path, $bytes);
        $doc->versions()->create(['version' => 1, 'path' => $path, 'original_name' => str($title)->slug().'.pdf', 'mime' => 'application/pdf',
            'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'uploaded_by' => $this->users['operations']->id]);

        return $doc;
    }

    private function clients(array $consultants): void
    {
        $flow = app(Onboarding::class);
        // name, category, county, contact, service, project, value, started (days ago), length, status, rating
        $rows = [
            ['Amani Hair Lounge', 'salon', 'Nairobi', 'Esther Wambui', 'Business Systems', 'Front desk and SOP rollout', 480000, 300, 90, 'completed', 5],
            ['Pwani Spa and Wellness', 'spa', 'Mombasa', 'Said Omar', 'Training', 'Client experience training programme', 360000, 260, 75, 'completed', 4],
            ['Kingsmen Barbershop', 'barbershop', 'Kiambu', 'James Njoroge', 'Recruitment', 'Senior barber recruitment', 220000, 210, 60, 'completed', 5],
            ['Lulu Nail Studio', 'nail_studio', 'Nairobi', 'Cynthia Moraa', 'Digital Growth', 'Website and online booking launch', 310000, 110, 100, 'under_review', null],
            ['Rift Glow Beauty Clinic', 'beauty_clinic', 'Nakuru', 'Dr Alice Koech', 'Management Consultancy', 'Management accountability programme', 650000, 80, 150, 'in_progress', null],
            ['Kisumu Beauty Academy', 'beauty_academy', 'Kisumu', 'Rose Akinyi', 'Training', 'Trainer development and curriculum review', 540000, 70, 60, 'in_progress', null],
            ['Zuri Crown Salon', 'salon', 'Nairobi', 'Beatrice Nduta', 'Business Setup', 'Second branch setup in Westlands', 890000, 45, 140, 'in_progress', null],
            ['Highland Grooming Co.', 'barbershop', 'Uasin Gishu', 'Eric Kiptoo', 'Business Systems', 'Stock and cash control setup', 275000, 25, 90, 'on_hold', null],
            ['Tausi Beauty Ventures', 'beauty_investor', 'Nairobi', 'Linda Wairimu', 'Business Setup', 'Launch plan for a new spa', 720000, 8, 120, 'not_started', null],
            ['Coral Touch Spa', 'spa', 'Kilifi', 'Fatma Ali', 'Recruitment', null, 260000, 12, 0, 'pending_approval', null],
            ['Mrembo Salon Buruburu', 'salon', 'Nairobi', 'Jane Muthoni', 'Management Consultancy', null, 300000, 6, 0, 'draft', null],
        ];
        $ops = [$this->users['operations'], $this->users['operations2']];
        foreach ($rows as $i => [$name, $category, $county, $contact, $service, $title, $value, $ago, $length, $status, $rating]) {
            $serviceId = ServiceCategory::where('name', $service)->value('id');
            $this->at($ago + 24);
            $client = Client::create(['name' => $name, 'category' => $category, 'county' => $county, 'status' => 'onboarding', 'employees' => mt_rand(4, 40), 'branches' => mt_rand(1, 3),
                'business_size' => 'small', 'referral_source' => ['referral', 'website', 'event', 'social_media'][$i % 4], 'account_manager_id' => $this->users['crm']->id,
                'description' => "$name serves walk-in and appointment clients in $county.", 'challenges' => 'Inconsistent service standards and limited visibility of daily performance.']);
            $client->contacts()->create(['name' => $contact, 'position' => 'Owner', 'phone' => '+254711000'.(101 + $i), 'whatsapp' => '+254711000'.(101 + $i),
                'email' => 'owner'.($i + 1).'@example.com', 'is_primary' => true]);
            $client->services()->sync([$serviceId]);
            $client->interactions()->create(['type' => 'call', 'body' => 'Introductory call. The owner wants clearer routines and better reporting.', 'user_id' => $this->users['crm']->id]);
            $flow->start($client);
            foreach (['profile', 'services', 'consultation'] as $step) {
                $flow->complete($client, $step);
            }
            if ($i !== 10) {
                $this->assessment($client, $i);
            }
            $this->at($ago + 6);
            $engagement = Engagement::create(['client_id' => $client->id, 'service_category_id' => $serviceId, 'title' => $title ?? "$service support", 'contract_value' => $value,
                'scope' => "Review current practice, agree priorities with the owner, implement the changes and hand over to the team.", 'status' => $title ? 'converted' : $status,
                'created_by' => $this->users['crm']->id] + ($title ? ['decided_by' => $this->users['director']->id, 'decided_at' => now()] : []));
            if (! $title) {
                continue;
            }
            foreach (['agreement', 'proposal', 'contract', 'project'] as $step) {
                $flow->complete($client, $step);
            }
            $this->at($ago);
            $project = Project::create(['engagement_id' => $engagement->id, 'client_id' => $client->id, 'service_category_id' => $serviceId, 'name' => $title, 'description' => $engagement->scope,
                'manager_id' => $ops[$i % 2]->id, 'start_date' => now()->toDateString(), 'due_date' => now()->addDays($length)->toDateString(), 'budget' => $value * 0.6, 'contract_value' => $value,
                'priority' => ['medium', 'high', 'medium', 'high'][$i % 4], 'status' => $status]);
            $this->projectWork($project, $consultants, $i, $length, $ago, $rating);
            $flow->complete($client, 'consultant');
            $this->billing($client, $project, $value, $ago, $status);
        }
        foreach ($consultants as $c) {
            $c->fresh()->refreshAvailability();
        }
        $this->at(0);
    }

    private function assessment(Client $client, int $i): void
    {
        $a = Assessment::create(['client_id' => $client->id, 'title' => 'Initial business assessment', 'assessor_id' => $this->users['operations']->id,
            'summary' => 'The team is committed and clients are loyal, but daily routines depend on the owner being present.']);
        foreach (AssessmentQuestion::orderBy('position')->get() as $q) {
            $a->responses()->create(['assessment_question_id' => $q->id, 'score' => min(5, max(1, mt_rand(1, 5) + ($i % 3 === 0 ? 1 : 0)))]
                + $q->only('category', 'area', 'prompt', 'recommendation', 'weight', 'position'));
        }
        app(AssessmentScoring::class)->complete($a);
        app(Onboarding::class)->complete($client, 'assessment');
    }

    private function projectWork(Project $project, array $consultants, int $i, int $length, int $ago, ?int $rating): void
    {
        $done = $project->status === 'completed';
        $team = [$consultants[$i % 5], $consultants[($i + 2) % 5]];
        foreach ($team as $n => $c) {
            $project->assignments()->create(['consultant_id' => $c->id, 'role' => $n ? 'Support consultant' : 'Lead consultant', 'allocation' => $n ? 15 : 30, 'assigned_by' => $project->manager_id]);
        }
        $elapsed = $done ? 1 : min(1, $ago / max(1, $length));
        $phases = [['Discovery', ['Review current records', 'Interview the owner and team leads']], ['Design', ['Draft the working plan', 'Agree priorities with the client']],
            ['Implementation', ['Roll out changes with the team', 'Coach supervisors on the new routine']], ['Handover', ['Measure early results', 'Prepare the handover pack']]];
        foreach ($phases as $p => [$name, $tasks]) {
            $start = $project->start_date->copy()->addDays((int) ($length * $p / 4));
            $end = $project->start_date->copy()->addDays((int) ($length * ($p + 1) / 4));
            $phaseDone = $elapsed >= ($p + 1) / 4 && $project->status !== 'not_started';
            $milestone = $project->milestones()->create(['name' => $name, 'due_date' => $end, 'consultant_id' => $team[0]->id]
                + ($phaseDone ? ['completed_at' => $end, 'approved_by' => $project->manager_id] : []));
            foreach ($tasks as $t => $taskTitle) {
                $current = ! $phaseDone && $elapsed >= $p / 4 && $project->status !== 'not_started';
                $late = $phaseDone && ($i + $p + $t) % 6 === 0;
                $project->tasks()->create(['milestone_id' => $milestone->id, 'title' => $taskTitle, 'assignee_id' => $team[$t % 2]->user_id, 'priority' => $t ? 'medium' : 'high',
                    'start_date' => $start, 'due_date' => $end, 'status' => $phaseDone ? 'done' : ($current ? 'in_progress' : 'todo'), 'progress' => $phaseDone ? 100 : ($current ? 30 + 20 * $t : 0),
                    'completed_at' => $phaseDone ? $end->copy()->addDays($late ? 4 : -1) : null]);
            }
            if ($p === 1 || $p === 3) {
                $title = $p === 1 ? 'Working plan' : 'Handover pack';
                $review = $p === 3 && $project->status === 'under_review';
                $d = $project->deliverables()->create(['title' => $title, 'milestone_id' => $milestone->id, 'due_date' => $end,
                    'status' => $review ? 'submitted' : ($phaseDone ? 'approved' : 'draft')]
                    + ($phaseDone ? ['submitted_by' => $team[0]->user_id, 'submitted_at' => $end] : []) + ($phaseDone && ! $review ? ['approved_by' => $project->manager_id, 'approved_at' => $end] : []));
                if ($phaseDone) {
                    $this->file($title, 'deliverable', ['owner_type' => 'project_deliverable', 'owner_id' => $d->id, 'project_id' => $project->id, 'client_id' => $project->client_id], $project->name);
                }
            }
        }
        if ($project->status !== 'not_started') {
            $project->comments()->create(['user_id' => $team[0]->user_id, 'body' => 'First site visit done. The team is open to the changes and the owner has shared last quarter\'s records.']);
        }
        if ($done) {
            $project->forceFill(['completed_at' => $project->due_date->copy()->setTime(15, 0), 'client_rating' => $rating, 'client_feedback' => 'The team now runs the day without waiting for me.'])->save();
        }
    }

    private function billing(Client $client, Project $project, int $value, int $ago, string $status): void
    {
        foreach ([[0.5, 0, 'Deposit'], [0.5, (int) $project->start_date->diffInDays($project->due_date), 'Balance']] as $n => [$share, $offset, $label]) {
            if ($offset > $ago) {
                continue;
            }
            $this->at($ago - $offset);
            $subtotal = $value * $share;
            $tax = round($subtotal * 0.16, 2);
            $invoice = Invoice::create(['client_id' => $client->id, 'project_id' => $project->id, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(14)->toDateString(),
                'description' => "$label for {$project->name}", 'subtotal' => $subtotal, 'tax' => $tax, 'total' => $subtotal + $tax, 'created_by' => $this->users['finance']->id]);
            $invoice->items()->create(['description' => "$label: {$project->name}", 'quantity' => 1, 'unit_price' => $subtotal, 'amount' => $subtotal]);
            $paidOn = $this->now->copy()->subDays(max(0, $ago - $offset - 7));
            if ($status === 'completed' || ($n === 0 && ! in_array($status, ['on_hold', 'not_started'], true))) {
                $invoice->payments()->create(['amount' => $status === 'in_progress' && $ago === 45 ? round($invoice->total / 2, 2) : $invoice->total, 'method' => $n ? 'bank_transfer' : 'mpesa',
                    'reference' => sprintf('DEMO%04d%d', $invoice->id, $n), 'paid_on' => $paidOn->toDateString(), 'recorded_by' => $this->users['finance']->id]);
                app(Onboarding::class)->complete($client, 'deposit');
            }
        }
    }

    private function leads(): void
    {
        $services = ServiceCategory::orderBy('id')->pluck('id');
        $rows = [
            ['Serenity Day Spa', 'spa', 'Nancy Wangari', 'website', 'new_enquiry', 180000, 2], ['Fade Factory Thika', 'barbershop', 'Tony Maina', 'whatsapp', 'new_enquiry', 90000, 1],
            ['Belle Femme Salon', 'salon', 'Caroline Jepkosgei', 'referral', 'contacted', 240000, 9], ['Malaika Nails', 'nail_studio', 'Sharon Adhiambo', 'social_media', 'consultation_scheduled', 150000, 12],
            ['Oasis Wellness Nanyuki', 'spa', 'Robert Mugo', 'event', 'consultation_completed', 410000, 20], ['Prestige Hair Academy', 'beauty_academy', 'Agnes Nyambura', 'phone', 'assessment_required', 520000, 25],
            ['Urban Curls Eldoret', 'salon', 'Mercy Jeptoo', 'website', 'proposal_prepared', 330000, 30], ['Bahari Beauty Bar', 'salon', 'Zainab Hassan', 'referral', 'proposal_sent', 275000, 38],
            ['Capital Barbers Group', 'barbershop', 'Victor Omondi', 'direct_marketing', 'negotiation', 780000, 46], ['Silk Touch Salon', 'salon', 'Ann Wanjiku', 'social_media', 'lost', 120000, 60],
            ['Savanna Skin Clinic', 'beauty_clinic', 'Dr Paul Mutiso', 'event', 'lost', 460000, 140],
        ];
        foreach ($rows as $i => [$business, $category, $contact, $source, $stage, $value, $ago]) {
            $this->at($ago);
            $lost = $stage === 'lost';
            $lead = Lead::create(['business_name' => $business, 'business_category' => $category, 'contact_name' => $contact, 'phone' => '+254722000'.(101 + $i), 'source' => $source, 'stage' => $stage,
                'estimated_value' => $value, 'service_category_id' => $services[$i % 6], 'assigned_to' => $this->users['crm']->id, 'county' => 'Nairobi',
                'enquiry' => 'Looking for support to run the business more consistently and grow repeat visits.',
                'next_follow_up' => $lost ? null : $this->now->copy()->addDays($i - 3)->toDateString(), 'lost_reason' => $lost ? ['Budget not available this year', 'Chose another provider'][$i % 2] : null,
                'closed_at' => $lost ? $this->now->copy()->subDays((int) ($ago / 2)) : null]);
            if ($stage === 'consultation_scheduled') {
                $lead->consultations()->create(['scheduled_at' => $this->now->copy()->addDays(3)->setTime(11, 0), 'channel' => 'video', 'host_id' => $this->users['crm']->id]);
            }
            if (! in_array($stage, ['new_enquiry'], true)) {
                $lead->interactions()->create(['type' => 'call', 'body' => 'Spoke with the owner about goals, team size and timing.', 'user_id' => $this->users['crm']->id]);
            }
        }
        // Clients that began as enquiries, so that conversion figures have a history.
        foreach (Client::with('primaryContact', 'services')->orderBy('id')->limit(6)->get() as $client) {
            Carbon::setTestNow($client->created_at->copy()->subDays(12));
            Lead::create(['business_name' => $client->name, 'business_category' => $client->category, 'contact_name' => $client->primaryContact->name, 'phone' => $client->primaryContact->phone,
                'source' => $client->referral_source, 'stage' => 'won', 'service_category_id' => $client->services->first()?->id, 'assigned_to' => $this->users['crm']->id,
                'client_id' => $client->id, 'closed_at' => $client->created_at]);
        }
    }
}
