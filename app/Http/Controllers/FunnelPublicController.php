<?php

namespace App\Http\Controllers;

use App\Exceptions\AppointmentSlotUnavailableException;
use App\Models\Appointment;
use App\Models\Contact;
use App\Models\Funnel;
use App\Models\Opportunity;
use App\Services\AvailabilitySlotCalculator;
use App\Services\CapturesLeads;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class FunnelPublicController extends Controller
{
    public function show(string $slug): View
    {
        $funnel = $this->publishedFunnel($slug);

        return view('funnels.public', ['funnel' => $funnel]);
    }

    /**
     * The same headline/form as show(), with no page chrome, meant to
     * fill the iframe public/embed.js puts on a client's own website.
     * This is the only route exempt from FrameGuard (see routes/web.php).
     * The form posts to the same store() endpoint as show().
     */
    public function embed(Request $request, string $slug): View
    {
        $funnel = $this->publishedFunnel($slug);

        return view('funnels.embed', [
            'funnel' => $funnel,
            'submitted' => $request->boolean('submitted'),
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        $funnel = $this->publishedFunnel($slug);

        // Honeypot: 'website' is hidden from humans (_lead-form.blade.php),
        // so only a form-filling bot sends it non-empty. Give it the exact
        // same thank-you response a real lead gets, before validation, so
        // nothing about the response tells it it was caught — but capture
        // nothing and write nothing to the session.
        if ($request->filled('website')) {
            return $this->thankYouRedirect($request, $funnel);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:255'],
        ]);

        // Shared with FacebookWebhookController — see CapturesLeads for
        // why this was extracted rather than duplicated a second time.
        $contact = app(CapturesLeads::class)->capture(
            $funnel->location_id,
            $validated['name'],
            $validated['email'],
            $validated['phone'],
            $funnel->name,
            $funnel->id
        );

        // Remembered so book(), if the visitor proceeds to booking next,
        // can pre-fill name/email/phone instead of making them retype it —
        // which is also where the casing/typo drift that used to cause a
        // duplicate Contact (see sessionContactFor()) actually came from.
        // Scoped by funnel slug in case a visitor has two different funnel
        // submissions active in the same session.
        //
        // Skipped for embedded submissions: from a cross-site iframe the
        // session cookie never comes back (SameSite=lax), so the write is
        // useless there (embedded visitors book in a new tab with fresh
        // fields), and it's a write a third-party page shouldn't get to
        // trigger. NOTE: 'embed' is client-supplied, so this does not stop
        // a hostile page POSTing without it — see the CLAUDE.md embed caveat.
        if (! $request->boolean('embed')) {
            session(["funnel_contact_id.{$funnel->slug}" => $contact->id]);
        }

        return $this->thankYouRedirect($request, $funnel);
    }

    /**
     * Where store() sends the visitor afterwards. Shared with the honeypot
     * path so a caught bot gets a byte-for-byte identical response.
     */
    private function thankYouRedirect(Request $request, Funnel $funnel): RedirectResponse
    {
        // Submitted from the embed widget, inside an iframe on a client's
        // site. There the session cookie is never sent back (SameSite=lax,
        // cross-site iframe), so the 'submitted' flash below would be lost
        // and the visitor would just see an empty form again. Carry the
        // thank-you state in the URL instead. It's only display state:
        // anyone could load ?submitted=1 and see a thank-you message,
        // which reveals nothing.
        if ($request->boolean('embed')) {
            return redirect()->route('funnels.public.embed', ['slug' => $funnel->slug, 'submitted' => 1]);
        }

        return redirect()->route('funnels.public.show', $funnel->slug)->with('submitted', true);
    }

    /**
     * Date-picker + slot-list step. Selecting a date is a plain GET with
     * ?date=..., re-rendering this same page with the slot list — chosen
     * over a JS/fetch() JSON endpoint (the Kanban-board pattern) because
     * it needs no new endpoint, no Alpine/fetch glue, and is trivially
     * testable with a plain HTTP GET; a full page round-trip per date
     * pick is an acceptable v1 trade-off for a foundational booking flow.
     */
    public function book(Request $request, string $slug): View
    {
        $funnel = $this->publishedFunnel($slug);

        if (! $funnel->calendar_id || ! $funnel->calendar) {
            return view('funnels.book-unavailable', ['funnel' => $funnel]);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = isset($validated['date']) ? Carbon::parse($validated['date']) : null;

        $calculator = new AvailabilitySlotCalculator();

        $slots = $date
            ? $calculator->getAvailableSlots($funnel->calendar, $date)
            : [];

        return view('funnels.book', [
            'funnel' => $funnel,
            'date' => $date,
            // UX only — the date picker's min. The calculator dropping
            // already-started slots is the real guard against past bookings.
            'minDate' => Carbon::now($calculator->resolveTimezone($funnel->calendar))->format('Y-m-d'),
            'slots' => $slots,
            'prefillContact' => $this->sessionContactFor($funnel),
        ]);
    }

    public function confirmBooking(Request $request, string $slug): RedirectResponse
    {
        $funnel = $this->publishedFunnel($slug);

        abort_if(! $funnel->calendar_id || ! $funnel->calendar, 404);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:255'],
        ]);

        $calendar = $funnel->calendar;
        $date = Carbon::parse($validated['date']);

        // CRITICAL: re-run the calculator right before booking, not just
        // when the page was first rendered — someone else may have taken
        // this slot in the meantime. If the submitted time isn't in the
        // freshly computed list any more, reject rather than double-book.
        $availableSlots = (new AvailabilitySlotCalculator())->getAvailableSlots($calendar, $date);

        $matchingSlot = collect($availableSlots)->first(
            fn (array $slot) => $slot['start']->format('H:i') === $validated['start_time']
        );

        if (! $matchingSlot) {
            return redirect()
                ->route('funnels.public.book', ['slug' => $funnel->slug, 'date' => $validated['date']])
                ->withErrors(['start_time' => __('Sorry, that time was just booked. Please choose another.')])
                ->withInput();
        }

        // The calculator returns slots in the calendar's resolved timezone
        // (calendar -> location -> UTC) — convert to UTC explicitly before
        // storing, since appointments.starts_at/ends_at are always UTC
        // (see the Appointment model) and Eloquent's datetime cast stores
        // whatever timezone the Carbon instance currently holds, it does
        // not convert for you.
        $startsAt = $matchingSlot['start']->clone()->setTimezone('UTC');
        $endsAt = $matchingSlot['end']->clone()->setTimezone('UTC');

        // Re-verified (inside sessionContactFor()) to actually belong to
        // this funnel's own location before we ever trust it — a session
        // value alone is never sufficient proof of tenancy.
        $sessionContact = $this->sessionContactFor($funnel);

        try {
            DB::transaction(function () use ($validated, $funnel, $startsAt, $endsAt, $sessionContact) {
                if ($sessionContact) {
                    // The visitor came from this funnel's own lead form
                    // (store() stashed this id) — use that Contact directly
                    // rather than re-doing an email lookup at all. This is
                    // both simpler and fully sidesteps the case/typo-drift
                    // matching problem a human retyping their email can
                    // cause; the fields are still editable, so update() here
                    // captures any correction (or a booking made for someone
                    // else) without creating a second Contact.
                    $contact = $sessionContact;
                    $contact->update([
                        'first_name' => $validated['name'],
                        'email' => $validated['email'],
                        'phone' => $validated['phone'],
                    ]);
                } else {
                    // No session-linked contact — e.g. a visitor landed here
                    // directly via a shared/bookmarked booking link without
                    // going through the lead form first. Fall back to a
                    // fresh lookup, matched case-insensitively: email
                    // addresses aren't case-sensitive, and a human retyping
                    // one (rather than it being carried through automatically
                    // above) is exactly where casing drift happens.
                    $contact = Contact::where('location_id', $funnel->location_id)
                        ->whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])
                        ->first();

                    if ($contact) {
                        $contact->update([
                            'first_name' => $validated['name'],
                            'phone' => $validated['phone'],
                        ]);
                    } else {
                        $contact = Contact::create([
                            'location_id' => $funnel->location_id,
                            'first_name' => $validated['name'],
                            'email' => $validated['email'],
                            'phone' => $validated['phone'],
                        ]);
                    }
                }

                // The earlier calculator re-check (above, before this
                // transaction even opened) only closes a "read a while
                // ago, slot got taken since" race — it's a plain read, so
                // two requests can both pass it at the exact same instant
                // and both reach here. This pessimistic lock closes that
                // true simultaneous-write gap: lock every non-cancelled
                // appointment on this calendar that overlaps the exact
                // slot being booked, then do the real overlap check
                // against THAT locked result, not the calculator's
                // earlier, pre-lock one. A concurrent request racing this
                // one either blocks here until this transaction commits
                // (then sees the row this one inserted and correctly
                // bails out below) or finds nothing to lock and proceeds
                // — which is exactly the "nothing exists yet" gap the new
                // (calendar_id, starts_at) unique index backstops; see
                // that migration's docblock.
                $lockedConflict = Appointment::where('calendar_id', $funnel->calendar_id)
                    ->where('status', '!=', 'cancelled')
                    ->where('starts_at', '<', $endsAt)
                    ->where('ends_at', '>', $startsAt)
                    ->lockForUpdate()
                    ->exists();

                if ($lockedConflict) {
                    throw new AppointmentSlotUnavailableException();
                }

                Appointment::create([
                    'location_id' => $funnel->location_id,
                    'calendar_id' => $funnel->calendar_id,
                    'contact_id' => $contact->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => 'requested',
                ]);

                // If the lead already has an Opportunity (created in store()
                // when they first submitted the funnel) and its pipeline has
                // a "Booking Requested" stage (the exact name DatabaseSeeder
                // and RegisteredUserController both seed), move it there via
                // moveToStage() — the only sanctioned way to change stage, so
                // OpportunityStageChanged still fires.
                $opportunity = Opportunity::where('location_id', $funnel->location_id)
                    ->where('contact_id', $contact->id)
                    ->latest()
                    ->first();

                if ($opportunity) {
                    $bookingRequestedStage = $opportunity->pipeline
                        ->stages()
                        ->where('name', 'Booking Requested')
                        ->first();

                    if ($bookingRequestedStage) {
                        $opportunity->moveToStage($bookingRequestedStage);
                    }
                }
            });
        } catch (AppointmentSlotUnavailableException|UniqueConstraintViolationException) {
            // The lockForUpdate() check above catches a conflict against
            // an already-existing row; the unique index catches the
            // "nothing existed yet to lock, two inserts raced" case
            // instead, surfacing here as a UniqueConstraintViolationException
            // from the Appointment::create() call itself. Both are the
            // same user-facing outcome: someone else got this slot first.
            return redirect()
                ->route('funnels.public.book', ['slug' => $funnel->slug, 'date' => $validated['date']])
                ->withErrors(['start_time' => __('Sorry, that time was just booked. Please choose another.')])
                ->withInput();
        }

        return redirect()->route('funnels.public.book.confirmed', $funnel->slug);
    }

    public function bookingConfirmed(string $slug): View
    {
        $funnel = $this->publishedFunnel($slug);

        return view('funnels.book-confirmed', ['funnel' => $funnel]);
    }

    /**
     * The Contact created by this funnel's own store() submission earlier
     * in this session, if one exists — re-verified against this funnel's
     * own location_id before ever being trusted for anything, since a
     * session value on its own is never sufficient proof of tenancy (the
     * same visitor's session could plausibly hold a contact id from a
     * different funnel/location's submission).
     */
    private function sessionContactFor(Funnel $funnel): ?Contact
    {
        $contactId = session("funnel_contact_id.{$funnel->slug}");

        if (! $contactId) {
            return null;
        }

        return Contact::where('location_id', $funnel->location_id)
            ->where('id', $contactId)
            ->first();
    }

    /**
     * Resolves a funnel by slug for anonymous visitors — bypasses the
     * BelongsToLocation scope explicitly (there's no authenticated user
     * for it to key off anyway) and 404s on unpublished/nonexistent slugs
     * alike, so an unpublished funnel's existence is never leaked.
     */
    private function publishedFunnel(string $slug): Funnel
    {
        return Funnel::withoutGlobalScopes()
            ->where('slug', $slug)
            ->where('is_published', true)
            ->firstOrFail();
    }
}
