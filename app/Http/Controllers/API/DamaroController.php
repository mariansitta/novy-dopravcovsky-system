<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\DocumentsRequestedRequest;
use App\Http\Requests\GetDriverLinkRequest;
use App\Http\Requests\TransportDeleteRequest;
use App\Http\Requests\TransportsExistRequest;
use App\Http\Requests\ExistingTransportsRequest;
use App\Http\Requests\ModifyDriverNoticeRequest;
use Illuminate\Support\Facades\Mail;
use App\Mail\NotifyMail;
use App\Models\CargoWeekSummary;
use App\Models\Status;
use App\Models\Transport;
use App\Models\TransportNotice;
use App\Models\User;
use App\Traits\DeleteTrait;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;

class DamaroController extends Controller
{
    use DeleteTrait;

    // Create transport copy and user copy if doesnt exists
    public function transport_request(DocumentsRequestedRequest $request){
        /*
        // If transport with transport_id exists delete
        $transport = Transport::where('transport_id', $request->transport['transport_id'])->first();

        if( isset($transport) ){
            $this->delete_files($transport->files);
            $transport->delete();
        }
        */
        
        $transport = Transport::withTrashed()->where('transport_id', $request->transport['transport_id'])->first();

        // If driver with driver_id doesnt exist create
        $user = User::where('driver_id', $request->driver['driver_id'])->first();

        $link = null;
        if( ! isset($user) ){
            $user = User::create([
                'driver_id' => $request->driver['driver_id'],
                'name' => $request->driver['name'],
                'email' => $request->driver['email'],
                'country' => $request->driver['country'],
            ]);

            $link = $user->generateLink(Str::random(32));
        } else {
            $link = route('transports.enter', [ 'token' => $user->token ]);
        }

        if (!$transport) {
            $transport = $user->transports()->create($request->transport);
        } else {

            //$this->delete_files($transport->files);

            if ($transport->trashed()) {
                $transport->restore();
            }

            // Živý súbor s {slot}_sent = 0 = čerstvý upload dopravcu čakajúci na
            // stiahnutie damarom – sync ho nesmie zmazať ani prepnúť na sent,
            // inak sa oprava nikdy nedostane do damara (exists() ju prestane ponúkať).
            $billPendingPickup = !$transport->bill_sent && $transport->files->where('type', 'bill')->isNotEmpty();
            $docsPendingPickup = !$transport->docs_sent && $transport->files->where('type', 'docs')->isNotEmpty();

            if (isset($request->transport['bill_file'])) {
                if (!$billPendingPickup) {
                    $this->delete_files($transport->files->where('type', 'bill'));
                    $transport->bill_sent = 1;
                    $transport->bill_file = $request->transport['bill_file'];
                    $transport->bill_returned_at = null;
                    $transport->bill_return_reason = null;
                }
            } elseif ($transport->bill_sent) {
                // Damaro súbor odstránilo (malo ho a už ho neposiela) = vrátenie.
                $this->delete_files($transport->files->where('type', 'bill'));
                $transport->bill_sent = 0;
                $transport->bill_file = null;
                $transport->bill_returned_at = now();
                $transport->bill_return_reason = $request->transport['driver_notice'] ?? null;
                TransportNotice::record($transport->id, $transport->bill_return_reason, 'return', 'bill');
            }
            // bill_sent = 0 a bez bill_file = súbor čaká na stiahnutie, nemaž ho

            if (isset($request->transport['docs_file'])) {
                if (!$docsPendingPickup) {
                    $this->delete_files($transport->files->where('type', 'docs'));
                    $transport->docs_sent = 1;
                    $transport->docs_file = $request->transport['docs_file'];
                    $transport->docs_returned_at = null;
                    $transport->docs_return_reason = null;
                }
            } elseif ($transport->docs_sent) {
                $this->delete_files($transport->files->where('type', 'docs'));
                $transport->docs_sent = 0;
                $transport->docs_file = null;
                $transport->docs_returned_at = now();
                $transport->docs_return_reason = $request->transport['driver_notice'] ?? null;
                TransportNotice::record($transport->id, $transport->docs_return_reason, 'return', 'docs');
            }
            // docs_sent = 0 a bez docs_file = súbor čaká na stiahnutie, nemaž ho

            /* update */
            $user = User::where('driver_id', $request->driver['driver_id'])->first();
            if ($user) {
                $transport->user_id = $user->id;
            }
            if (isset($request->transport['loading_date'])) {
                $transport->loading_date = $request->transport['loading_date'];
            }
            if (isset($request->transport['loading'])) {
                $transport->loading = $request->transport['loading'];
            }
            if (isset($request->transport['unloading'])) {
                $transport->unloading = $request->transport['unloading'];
            }
            if (isset($request->transport['ldm'])) {
                $transport->ldm = $request->transport['ldm'];
            }
            if (isset($request->transport['weight'])) {
                $transport->weight = $request->transport['weight'];
            }
            if (isset($request->transport['timocom_id'])) {
                $transport->timocom_id = $request->transport['timocom_id'];
            }
            if (isset($request->transport['raal_id'])) {
                $transport->raal_id = $request->transport['raal_id'];
            }
            if (isset($request->transport['driver_plate_number'])) {
                $transport->driver_plate_number = $request->transport['driver_plate_number'];
            }
            if (isset($request->transport['driver_price'])) {
                $transport->driver_price = $request->transport['driver_price'];
            }

            if (isset($request->transport['driver_notice'])) {
                if ($transport->driver_notice != $request->transport['driver_notice']) {
                    TransportNotice::record($transport->id, $request->transport['driver_notice'], 'notice');
                }
                $transport->driver_notice = $request->transport['driver_notice'];
            } else {
                $transport->driver_notice = null;
            }

            $transport->invoice_type = $request->transport['invoice_type'] ?? null;

            if (array_key_exists('company_id', $request->transport)) {
                $transport->company_id = $request->transport['company_id'] ?: null;
            }

            $transport->save();
        }

        $bill = isset($transport) && (isset($transport->bill) && !($transport->bill_sent) && is_readable($transport->bill->get_path()));
        $docs = isset($transport) && (isset($transport->docs) && !($transport->docs_sent) && is_readable($transport->docs->get_path()));
        $due_date = optional($transport)->due_date;
        $driver_notice = optional($transport)->driver_notice;

        return response()->json([
            'link' => isset($link) ? $link : null,
            'transport_id' => $transport->id,
            'bill' => $bill,
            'docs' => $docs,
            'due_date' => $due_date,
            'driver_notice' => $driver_notice,
            'bill_uploaded_at' => optional($transport)->uploadedAtFor('bill'),
            'docs_uploaded_at' => optional($transport)->uploadedAtFor('docs'),
        ], 200);
    }

    // Request existing driver url or create driver and return url
    public function transport_url(GetDriverLinkRequest $request){
        $transport = Transport::where('transport_id', $request->transport_id)->first();
    
        $link = route('transports.enter', ['token' => optional($transport)->user->token]);
    
        return response()->json([
            //'link' => isset($transport) ? $transport->user->link : null,
            'link' => $link,
        ], 200);
    }
    

    // Damaro: Notify old drivers action - Check if transports exist by array of transport_ids
    public function transports_exist(TransportsExistRequest $request){
        $transport_ids = Transport::whereIn('transport_id', $request->transports ? $request->transports : [])->get()->pluck('transport_id');

        return response()->json([
            'transports' => $transport_ids,
        ], 200);
    }

    // Damaro: Delete driver action - Delete transport
    public function transport_delete(TransportDeleteRequest $request){
        $transport = Transport::where('transport_id', $request->id)->first();
        $exists = isset($transport);

        if($exists){
            // Živý súbor s {slot}_sent = 0 = čerstvý upload dopravcu čakajúci na
            // stiahnutie damarom – výmena dopravcu ho nesmie zmazať, inak sa doklad
            // stratí (rovnaký guard ako v transport_request()). Transport sa zmaže,
            // ale súbor ostane živý a vyzdvihne ho withUnsentFiles(), ktoré pracuje
            // s withTrashed().
            foreach ($transport->files as $file) {
                if (in_array($file->type, ['bill', 'docs'], true) && ! $transport->{$file->type . '_sent'}) {
                    continue;
                }

                $file->delete();
            }

            $transport->delete();
        }

        return response([
            'exists' => $exists,
        ], 200);
    }

    // Damaro: Set invoice payment date - Update status
    public function transport_payment(TransportDeleteRequest $request){
        $transport = Transport::where('transport_id', $request->id)->firstOrFail();

        $transport->status_id = Status::where('slug', 'paid')->first()->id;
        if ($request->paid_at && is_null($transport->paid_at)) {
            $transport->paid_at = $request->paid_at;
        }
        $transport->save();

        return response([], 200);
    }

    // Delete transports which doesnt exists in damaro (both files uploaded)
    public function existing_transports(ExistingTransportsRequest $request) {
        $transportIds = $request->input('tranports_ids', []);

        $transports_delete_ids = array();
        $transports_delete = Transport::whereNotIn('transport_id', $transportIds)->with('files')->get();

        foreach ($transports_delete as $transport) {
            // Doklad nahratý dopravcom, ktorý si damaro ešte nestiahol (napr. upload počas
            // behu hodinového jobu po /transports/get) – zmazaním by sa nenávratne stratil.
            $pendingPickup = (! $transport->bill_sent && $transport->hasLiveFile('bill'))
                || (! $transport->docs_sent && $transport->hasLiveFile('docs'));

            if ($transport->bill_file && $transport->docs_file && ! $pendingPickup) {
                $this->delete_files($transport->files);
                $transport->delete();
                $transports_delete_ids[] = $transport->transport_id;
            }
        }

        sort($transports_delete_ids);
        return response()->json([
            'delete' => $transports_delete_ids,
        ], 200);
    }

    // Modify driver_notice of transport
    public function modify_driver_notice(ModifyDriverNoticeRequest $request) {
        $transport = Transport::withTrashed()->where('transport_id', $request->id)->firstOrFail();
        $uploadedStatus = Status::where('slug', 'uploaded')->first();
        $paidStatus = Status::where('slug', 'paid')->first();

        if (isset($request->driver_notice)) {
            $sendemail = false;

            if ($transport->driver_notice != $request->driver_notice) {
                $sendemail = true;
                TransportNotice::record($transport->id, $request->driver_notice, 'notice');
            }
            $transport->driver_notice = $request->driver_notice;

            // Poradie delete→notice (edit modal v damare posiela kôš a Uložiť ako
            // samostatné requesty): dôvod vrátenia doplň k už vrátenému slotu.
            // Pri zmene textu prepíš aj existujúci dôvod – v damare je poznámka
            // jedna spoločná a najnovší text je ten platný.
            foreach (['bill', 'docs'] as $slot) {
                if ($transport->isSlotReturned($slot)
                    && ($sendemail || $transport->{$slot . '_return_reason'} === null)) {
                    $transport->{$slot . '_return_reason'} = $request->driver_notice;
                }
            }

            if ($transport->status_id !== $paidStatus->id && ($transport->bill_sent || $transport->docs_sent)) {
                $transport->status_id = $uploadedStatus->id;
            }

            if ($sendemail && isset($transport->user->notify_email)) {

                $lang = in_array($transport->user->country, ['SK', 'CZ']) ? 'sk' : 'en';

                $link = route('transports.enter', [ 'token' => $transport->user->token]);
                Mail::to($transport->user->notify_email)->send(new NotifyMail($transport->number, $request->driver_notice, $link, $lang));
            }
        } else {
            $transport->driver_notice = null;
        }
        $transport->save();

        return response()->json([
        ], 200);
    }

    // Update cargo-specific fields for an already-synced transport
    public function update_cargo(Request $request) {
        $transport = Transport::withTrashed()
            ->where('transport_id', $request->input('transport_id'))
            ->first();

        if (!$transport) {
            return response()->json(['error' => 'Transport not found'], 404);
        }

        $transport->order_id                  = $request->input('order_id');
        $transport->cargo_vehicle_plate       = $request->input('cargo_vehicle_plate');
        $transport->cargo_vehicle_description = $request->input('cargo_vehicle_description');
        $transport->cargo_week                = $request->input('cargo_week');
        $transport->cargo_date                = $request->input('cargo_date');
        $transport->pdf_pin                   = $request->input('pdf_pin');
        $transport->loadings_json             = $request->input('loadings', []);
        $transport->unloadings_json           = $request->input('unloadings', []);
        $transport->distance                  = $request->input('distance');
        $transport->price_per_km              = $request->input('price_per_km');
        $transport->invoice_type              = $request->input('invoice_type');
        $transport->save();

        return response()->json(['ok' => true], 200);
    }

    // Súhrn trasy cargo vozidla po týždňoch (km, prejazdy, mýto, sadzby) – súhrn pod tabuľkou cargo
    public function update_cargo_week_summaries(Request $request) {
        $plate = $request->input('vehicle_plate');

        if (!$plate) {
            return response()->json(['error' => 'Missing vehicle_plate'], 422);
        }

        foreach ((array) $request->input('summaries', []) as $summary) {
            if (empty($summary['cargo_week'])) {
                continue;
            }

            CargoWeekSummary::updateOrCreate(
                ['vehicle_plate' => $plate, 'cargo_week' => (int) $summary['cargo_week']],
                [
                    'route_km'              => $summary['route_km'] ?? null,
                    'route_km_outside_at'   => $summary['route_km_outside_at'] ?? null,
                    'route_km_at'           => $summary['route_km_at'] ?? null,
                    'route_empty_km'        => $summary['route_empty_km'] ?? null,
                    'toll_eur'              => $summary['toll_eur'] ?? null,
                    'route_missing'         => (int) ($summary['route_missing'] ?? 0),
                    'route_error'           => !empty($summary['route_error']),
                    'rates'                 => json_decode($summary['rates'] ?? 'null', true) ?: null,
                ]
            );
        }

        return response()->json(['ok' => true], 200);
    }

    // create link for new user
    public function assign_driver_link(Request $request) {

        // If driver with driver_id doesnt exist create
        $user = User::where('driver_id', $request->driver['driver_id'])->first();

        $link = null;
        if( ! isset($user) ){
            $user = User::create([
                'driver_id' => $request->driver['driver_id'],
                'name' => $request->driver['name'],
                'email' => $request->driver['email'],
                'country' => $request->driver['country'],
            ]);

            $link = $user->generateLink(Str::random(32));
        } else {
            $link = route('transports.enter', [ 'token' => $user->token ]);
        }

        return response()->json([
            'link' => $link,
        ], 200);
    }
}
