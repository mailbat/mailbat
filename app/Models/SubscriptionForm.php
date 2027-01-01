<?php

namespace App\Models;

use App\Enums\ConsentSource;
use App\Enums\SettingField;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriptionFormType;
use Database\Factories\SubscriptionFormFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A public form visitors subscribe to a mailing list with: a hosted page of the application or an HTML form embedded
 * into another website. Both post to the same address (see SubscriptionFormController).
 *
 * @property int $id
 * @property string $uuid
 * @property int $mailing_list_id
 * @property string $name
 * @property SubscriptionFormType $type
 * @property string $heading
 * @property string|null $description
 * @property string $button_label
 * @property string|null $success_message
 * @property bool $collects_names
 * @property bool $requires_captcha whether a submission has to carry a solved proof-of-work captcha (see ProofOfWorkCaptcha)
 * @property string|null $redirect_url
 * @property bool $is_active
 * @property int $submissions_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MailingList $mailingList
 * @property-read Collection<int, CustomField> $customFields
 */
#[Fillable(['mailing_list_id', 'name', 'type', 'heading', 'description', 'button_label', 'success_message', 'collects_names', 'requires_captcha', 'redirect_url', 'is_active'])]
class SubscriptionForm extends Model
{
    /** @use HasFactory<SubscriptionFormFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'collects_names' => true,
        'requires_captcha' => false,
        'is_active' => true,
        'submissions_count' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SubscriptionFormType::class,
            'collects_names' => 'boolean',
            'requires_captcha' => 'boolean',
            'is_active' => 'boolean',
            'submissions_count' => 'integer',
        ];
    }

    /**
     * The uuid is the public identifier in the form's address; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The list the form subscribes visitors to.
     *
     * @return BelongsTo<MailingList, $this>
     */
    public function mailingList(): BelongsTo
    {
        return $this->belongsTo(MailingList::class);
    }

    /**
     * The custom fields the form asks for, besides the email address and the name.
     *
     * @return BelongsToMany<CustomField, $this>
     */
    public function customFields(): BelongsToMany
    {
        return $this->belongsToMany(CustomField::class)->orderBy('custom_fields.label');
    }

    /**
     * The privacy policy address from the system settings. While it is set, the forms ask the visitor to accept the
     * policy; without it they have no such checkbox.
     */
    public static function privacyPolicyUrl(): ?string
    {
        $url = Setting::getValue(SettingField::SitePrivacyPolicyUrl->value);

        return filled($url) ? (string) $url : null;
    }

    /**
     * Whether the form takes subscriptions: it is switched on and its list is not archived.
     */
    public function acceptsSubscriptions(): bool
    {
        return $this->is_active && ! $this->mailingList->is_archived;
    }

    /**
     * Whether visitors are sent to another website after subscribing: an embedded form with a redirect address.
     */
    public function redirectsAway(): bool
    {
        return $this->type === SubscriptionFormType::Embedded && filled($this->redirect_url);
    }

    /**
     * The HTML of the form, to paste into another website. It posts to the application and carries the honeypot field.
     */
    public function embedCode(): string
    {
        return trim(view('subscription-forms.embed', ['form' => $this])->render());
    }

    /**
     * The text shown after a successful subscription: the form's own, or the default one for the list.
     */
    public function successText(): string
    {
        if (filled($this->success_message)) {
            return $this->success_message;
        }

        return $this->mailingList->requires_double_opt_in
            ? __('subscription_forms.public.success_double_opt_in')
            : __('subscription_forms.public.success');
    }

    /**
     * Put the address on the form's list and count the submission.
     *
     * A new address is created waiting for confirmation on a double opt-in list and subscribed otherwise. On a double
     * opt-in list the membership waits for confirmation whoever the address belongs to, so the list's mail only goes to
     * it once it is confirmed (the confirmation mail goes out when it is put on the list, see
     * MailingListSubscriptionObserver). An existing subscriber keeps
     * the name stored, the form only fills in what is missing. One who unsubscribed signs up again the same way as
     * a new address; a bounced address stays bounced. An address already on the list is left as it is, and the visitor
     * sees the same answer, so the form does not tell who is on the list. One still waiting to confirm it gets the
     * confirmation mail again, at most once in MailingListSubscription::CONFIRMATION_MAIL_INTERVAL_MINUTES; one who
     * had unsubscribed from it is put back on it (see rejoin()).
     *
     * The membership records where the consent came from: this form and the visitor's IP address.
     *
     * The custom field values the visitor gave are stored the same way: they only fill in what the subscriber has not
     * got yet.
     *
     * @param  array{email: string, first_name?: string|null, last_name?: string|null, attributes?: array<string, mixed>}  $details
     */
    public function subscribe(array $details, ?string $ipAddress = null): Subscriber
    {
        return DB::transaction(function () use ($details, $ipAddress): Subscriber {
            $mailingList = $this->mailingList;
            $subscriber = Subscriber::query()->where('email', $details['email'])->lockForUpdate()->first() ?? new Subscriber(['email' => $details['email']]);

            $this->increment('submissions_count');

            $membership = $subscriber->exists
                ? MailingListSubscription::query()->where('mailing_list_id', $mailingList->getKey())->where('subscriber_id', $subscriber->getKey())->first()
                : null;

            if ($membership) {
                $membership->setRelation('subscriber', $subscriber)->setRelation('mailingList', $mailingList);

                if ($subscriber->status !== SubscriberStatus::Bounced && ($subscriber->status === SubscriberStatus::Unsubscribed || ! is_null($membership->unsubscribed_at))) {
                    $this->rejoin($membership, $ipAddress);
                } elseif ($membership->awaitsConfirmation()) {
                    $membership->resendConfirmationMail();
                }

                return $subscriber;
            }

            $subscriber->first_name ??= $details['first_name'] ?? null;
            $subscriber->last_name ??= $details['last_name'] ?? null;

            if (! $subscriber->exists || in_array($subscriber->status, [SubscriberStatus::Unconfirmed, SubscriberStatus::Unsubscribed], true)) {
                $subscriber->status = $mailingList->requires_double_opt_in ? SubscriberStatus::Unconfirmed : SubscriberStatus::Subscribed;
            }

            $subscriber->setAttribute('attributes', [...($details['attributes'] ?? []), ...($subscriber->getAttribute('attributes') ?? [])] ?: null);

            $subscriber->save();
            $mailingList->subscribers()->attach($subscriber, ConsentSource::Form->membership($this->name, $ipAddress));

            return $subscriber;
        });
    }

    /**
     * Put a subscriber who had unsubscribed from the form's list back on it, with the consent of this sign-up: the
     * membership is recorded again as new, and waits for confirmation on a double opt-in list. Only this list comes
     * back; the others the subscriber unsubscribed from stay so.
     */
    private function rejoin(MailingListSubscription $membership, ?string $ipAddress): void
    {
        $subscriber = $membership->subscriber;
        $requiresConfirmation = $this->mailingList->requires_double_opt_in;

        if ($subscriber->status === SubscriberStatus::Unsubscribed) {
            $subscriber->update(['status' => $requiresConfirmation ? SubscriberStatus::Unconfirmed : SubscriberStatus::Subscribed]);
        }

        $membership->forceFill([
            ...ConsentSource::Form->membership($this->name, $ipAddress),
            'requires_confirmation' => $requiresConfirmation,
            'confirmed_at' => null,
            'confirmed_ip_address' => null,
            'unsubscribed_at' => null,
            'created_at' => now(),
        ])->save();

        if ($membership->awaitsConfirmation()) {
            $membership->resendConfirmationMail();
        }
    }
}
