<?php

namespace App\Support;

use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\Shipment;
use App\Models\ShipmentMessage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Messagerie expéditeur ↔ livreur attribué (C19/L19) : seulement sur une mission de la place de marché, pièces privées. */
class ShipmentChat
{
    public const OPEN = ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'FAILED_ATTEMPT', 'RESCHEDULED', 'RETURN_PENDING', 'RETURNING'];

    /** Écriture possible pendant la mission et 24 h après sa clôture. */
    public static function writable(Shipment $s): bool
    {
        return in_array($s->status, self::OPEN, true) || (in_array($s->status, ['DELIVERED', 'RETURNED'], true) && $s->updated_at->gt(now()->subDay()));
    }

    public static function list(Shipment $s, string $viewer): array
    {
        $other = $viewer === 'sender' ? 'courier' : 'sender';
        ShipmentMessage::where(['shipment_id' => $s->id, 'author_side' => $other])->whereNull('read_at')->update(['read_at' => now()]);

        return ShipmentMessage::where('shipment_id', $s->id)->orderBy('id')->limit(500)->get()->map(fn ($m) => [
            'id' => $m->public_id, 'side' => $m->author_side, 'mine' => $m->author_side === $viewer, 'body' => $m->body,
            'attachment' => $m->attachment_path ? ['mime' => $m->attachment_mime] : null, 'read_at' => $m->read_at, 'created_at' => $m->created_at,
        ])->all();
    }

    public static function send(Shipment $s, User $u, string $side, ?string $body, ?UploadedFile $f, ?string $key): ShipmentMessage
    {
        if (! ($s->snapshot['marketplace'] ?? false) || ! $s->courier_id) {
            throw DomainError::rule('chat_unavailable', 'Messagerie disponible uniquement avec un livreur attribué.');
        }
        if (! self::writable($s)) {
            throw DomainError::rule('chat_closed', 'La conversation est close pour cette livraison.');
        }
        $body = $body !== null ? trim($body) : null;
        if (($body === null || $body === '') && ! $f) {
            throw DomainError::rule('empty_message', 'Écrivez un message ou joignez une photo.');
        }
        if ($key && ($dup = ShipmentMessage::where('idempotency_key', $side.':'.$u->id.':'.$key)->first())) {
            return $dup; // nouvel essai après coupure réseau : pas de doublon
        }
        $path = $f ? $f->storeAs('private/messages/'.$s->public_id, Str::uuid().'.'.$f->extension(), 'local') : null;
        $m = ShipmentMessage::create(['shipment_id' => $s->id, 'author_id' => $u->id, 'author_side' => $side, 'body' => $body ?: null,
            'attachment_path' => $path, 'attachment_mime' => $f?->getMimeType(), 'idempotency_key' => $key ? $side.':'.$u->id.':'.$key : null]);
        $preview = $body ? Str::limit($body, 120) : 'Photo';
        if ($side === 'sender') {
            $cu = CourierProfile::with('user')->find($s->courier_id)?->user;
            $cu && Tenant::notifyUser($cu, 'message', 'Message de l\'expéditeur — '.$s->reference, 'l:/missions/'.$s->public_id, $preview);
        } else {
            $req = DeliveryRequest::where('shipment_id', $s->id)->with('sender')->first();
            $req?->sender && Tenant::notifyUser($req->sender, 'message', 'Message du livreur — '.$s->reference, 's:/demandes/'.$req->public_id, $preview);
        }

        return $m;
    }

    public static function attachment(Shipment $s, string $id)
    {
        $m = ShipmentMessage::where(['shipment_id' => $s->id, 'public_id' => $id])->whereNotNull('attachment_path')->firstOrFail();

        return Storage::disk('local')->response($m->attachment_path, null, ['Content-Type' => $m->attachment_mime, 'Cache-Control' => 'private, no-store']);
    }
}
