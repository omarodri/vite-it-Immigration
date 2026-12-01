<?php

namespace App\Http\Requests\Client;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 64 — Clientes Empresa.
 *
 * This request now acts as a dispatcher that delegates to the appropriate
 * type-specific request (Person or Company) based on the incoming `type`
 * field. Keeping a single public entry point preserves the existing route
 * and controller signatures while letting the validation rules diverge.
 */
class StoreClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('clients.create');
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->delegate()->rules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->delegate()->messages();
    }

    /**
     * Build the type-specific request that owns the rules. It inherits this
     * request's route and user resolvers (Spec 74 — see CLAUDE.md G28).
     */
    private function delegate(): FormRequest
    {
        $child = $this->input('type', Client::TYPE_PERSON) === Client::TYPE_COMPANY
            ? new StoreCompanyClientRequest()
            : new StorePersonClientRequest();

        $child->setContainer(app());
        $child->setRouteResolver($this->getRouteResolver());
        $child->setUserResolver($this->getUserResolver());

        return $child;
    }

    protected function prepareForValidation(): void
    {
        // Mirror the type-specific defaults so dispatched rules see a coherent payload.
        if (! $this->has('type')) {
            $this->merge(['type' => 'person']);
        }

        if (! $this->has('status')) {
            $this->merge(['status' => 'prospect']);
        }

        // Spec 74 — validate (and enforce uniqueness on) the stored form of the email.
        // Non-string input (e.g. an array) is left to the 'email' rule → 422, not a TypeError.
        if ($this->has('email') && (is_string($this->input('email')) || $this->input('email') === null)) {
            $this->merge(['email' => Client::normalizeEmail($this->input('email'))]);
        }
    }
}
