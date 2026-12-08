<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Edo\Drivers\Sbis\SbisSignatureEvidence;
use PHPUnit\Framework\TestCase;

final class SbisSignatureEvidenceTest extends TestCase
{
    private function file(string $id, string $inn, string $qualified = 'Да'): array
    {
        return ['Идентификатор' => $id, 'Файл' => ['Имя' => $id . '.pdf'], 'Подпись' => [[
            'Сертификат' => ['ИНН' => $inn, 'Квалифицированный' => $qualified, 'Отпечаток' => 'ABC'],
        ]]];
    }

    public function testWrongCertificateAndUnqualifiedSignatureAreNotConfirmation(): void
    {
        $document = ['Вложение' => [$this->file('one', '123')]];
        $sign = ['certificate' => 'abc', 'attachments' => ['one']];
        $this->assertTrue(SbisSignatureEvidence::contains($document, $sign));
        $this->assertFalse(SbisSignatureEvidence::contains($document, [...$sign, 'certificate' => 'DEF']));
        $this->assertFalse(SbisSignatureEvidence::contains($document, [...$sign, 'attachments' => ['one', 'two']]));
        $document['Вложение'][0] = $this->file('one', '123', 'Нет');
        $this->assertFalse(SbisSignatureEvidence::contains($document, $sign));
    }

    public function testPrimaryPdfBatchMustAllBeSignedByTheParty(): void
    {
        $document = ['Вложение' => [$this->file('one', '123'), $this->file('two', '456')]];
        $this->assertFalse(SbisSignatureEvidence::signedBy($document, '123'));
        $this->assertFalse(SbisSignatureEvidence::signedBy($document, '456'));
        $document['Вложение'][1] = $this->file('two', '123');
        $this->assertTrue(SbisSignatureEvidence::signedBy($document, '123'));
    }

    public function testServiceSignatureCannotBeUsedAsSignatureOfBusinessDocument(): void
    {
        $file = $this->file('service', '123');
        $file['Служебный'] = 'Да';
        $this->assertFalse(SbisSignatureEvidence::signedBy(['Вложение' => [$file]], '123'));
    }

    public function testAuthorizedIndividualCertificateCanRepresentOrganization(): void
    {
        $file = $this->file('one', 'individual');
        $file['Подпись'][0]['Сертификат']['Доверенность'] = [['ИННДоверителя' => 'organization']];
        $this->assertTrue(SbisSignatureEvidence::signedBy(['Вложение' => [$file]], 'organization'));
        $this->assertFalse(SbisSignatureEvidence::signedBy(['Вложение' => [$file]], 'another'));
    }

    public function testStageSignatureIsResolvedByIdWithoutLosingRootFiles(): void
    {
        $document = ['Вложение' => [['Идентификатор' => 'one', 'Файл' => ['Имя' => 'one.pdf']]],
            'Этап' => [['Вложение' => [$this->file('one', '123')]]]];
        $this->assertTrue(SbisSignatureEvidence::contains($document, ['certificate' => 'ABC', 'attachments' => ['one']]));
    }
}
