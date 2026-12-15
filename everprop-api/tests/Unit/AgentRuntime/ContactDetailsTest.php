<?php

namespace Tests\Unit\AgentRuntime;

use App\Domain\AgentRuntime\Tools\ContactDetails;
use PHPUnit\Framework\TestCase;

final class ContactDetailsTest extends TestCase
{
    public function test_free_text_summaries_redact_contact_details_instead_of_repeating_third_party_data(): void
    {
        $contacts = new ContactDetails;
        foreach (['+54 9 388 555 0166', '+5493885550166', '388-555-0166', '(388) 555 0166',
            '＋５４ ９ ３８８ ５５５ ０１６６', "+54 9 388\u{200B} 555 0166", 'vecino@example.test'] as $contact) {
            $clean = $contacts->redactSummary('Consulta por Huasi; el contacto del vecino es '.$contact.'.');
            $this->assertSame('Consulta por Huasi; el contacto del vecino es [contacto omitido].', $clean, $contact);
            $this->assertSame($clean, $contacts->redactSummary($clean));
        }
        $text = 'Consulta por Huasi, pide 36 cuotas de USD 20.000 y visitar el 2026-12-15 a las 10:00.';
        $this->assertSame($text, $contacts->redactSummary($text));
        $this->assertSame('El teléfono del vecino es [contacto omitido] pesos.',
            $contacts->redactSummary('El teléfono del vecino es 3885550166 pesos.'));
        $this->assertSame('El teléfono de su vecino es [contacto omitido].',
            $contacts->redactSummary('El teléfono de su vecino es 388/555/0166.'));
        $this->assertSame('Su vecino: [contacto omitido].', $contacts->redactSummary('Su vecino: 5550166.'));
    }

    public function test_large_amounts_dates_and_measurements_do_not_become_contact_numbers(): void
    {
        $contacts = new ContactDetails;
        foreach (['Consulta presupuesto ARS 1000000000.', 'Consulta presupuesto 1000000000 pesos.',
            'Consulta superficie 1234567890 m2.', 'Consulta un terreno de 12.345.678 metros cuadrados.',
            'Pide visitar el 15-12-2026 a las 10:00.', 'Consulta por 1200000 de presupuesto.'] as $text) {
            $this->assertSame($text, $contacts->redactSummary($text));
        }
    }
}
