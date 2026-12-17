<?php

namespace App\Models;

use App\Enums\PiValidationStatus;
use Illuminate\Database\Eloquent\Model;

class PiValidation extends Model
{
    /**
     * Voce assegnata automaticamente alla fattura quando le si collega un pagamento anticipato
     * (cercata per nome: le voci di validazione non vengono modificate)
     */
    public const ADVANCE_PAYMENT = 'Pagamento anticipato';

    protected $fillable = [
        'name',
        'description',
        'order',
        'pi_validation_status'
    ];

    protected $casts = [
        'pi_validation_status' => PiValidationStatus::class,
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
