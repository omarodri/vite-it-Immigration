<?php

namespace App\Http\Requests\Client;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Spec 64 — Clientes Empresa.
 *
 * Dispatcher: routes the update payload to the correct type-specific request
 * based on the *current* client's type (not the incoming payload — type is
 * immutable after creation).
 */
class UpdateClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('clients.update');
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->delegate()->rules();

        // Block type mutation post-creation. The user may send `type` in the
        // payload, but only the existing value is accepted — anything else
        // becomes a 422.
        $rules['type'] = ['sometimes', Rule::in([$this->clientType()])];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->delegate()->messages();
    }

    protected function prepareForValidation(): void
    {
        // Spec 74 — validate (and enforce uniqueness on) the stored form of the email.
        // Non-string input (e.g. an array) is left to the 'email' rule → 422, not a TypeError.
        if ($this->has('email') && (is_string($this->input('email')) || $this->input('email') === null)) {
            $this->merge(['email' => Client::normalizeEmail($this->input('email'))]);
        }
    }

    private function clientType(): string
    {
        $client = $this->route('client');

        return ($client instanceof Client) ? $client->type : Client::TYPE_PERSON;
    }

    /**
     * Build the type-specific request that owns the rules.
     *
     * Spec 74 — the child is a fresh Request instance, so it must inherit this
     * request's route and user resolvers. Without the route resolver,
     * `$this->route('client')` returns null inside the child, the unique rules
     * end up as `->ignore(null)` and the client's own email/phone/tax_id
     * collide with itself on every update.
     */
    private function delegate(): FormRequest
    {
        $child = $this->clientType() === Client::TYPE_COMPANY
            ? new UpdateCompanyClientRequest()
            : new UpdatePersonClientRequest();

        $child->setContainer(app());
        $child->setRouteResolver($this->getRouteResolver());
        $child->setUserResolver($this->getUserResolver());

        return $child;
    }
}
