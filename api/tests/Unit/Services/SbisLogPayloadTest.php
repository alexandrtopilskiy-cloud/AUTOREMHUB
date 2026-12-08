<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Edo\Drivers\Sbis\SbisLogPayload;
use PHPUnit\Framework\TestCase;

final class SbisLogPayloadTest extends TestCase
{
    public function testMasksSecretsInsideFreeTextAndEnglishPayloadFields(): void
    {
        $value = SbisLogPayload::redact([
            'message' => 'timeout https://files.example/private?token=PRIVATE Bearer PRIVATE password=PRIVATE',
            'details' => '{"password":"PRIVATE","token":"PRIVATE"}',
            'signature_base64' => 'PRIVATE', 'pin' => 'PRIVATE', 'authorization' => 'PRIVATE',
            'file_content' => 'PRIVATE', 'xml_content' => 'PRIVATE', 'login' => 'PRIVATE',
        ]);
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('PRIVATE', $json);
        $this->assertStringNotContainsString('https://files.example', $json);
        $this->assertTrue($value['pin']['redacted']);
    }

    public function testKeepsFullStructureAndRemovesFilesSignaturesLinksAndCredentials(): void
    {
        $response = ['Этап' => [['Идентификатор' => 'stage', 'Действие' => [['Название' => 'Отправить']],
            'Вложение' => [['Файл' => ['ДвоичныеДанные' => 'PRIVATE-FILE', 'Ссылка' => 'https://private-url'],
                'Подпись' => [['Файл' => ['ДвоичныеДанные' => 'PRIVATE-SIGNATURE']]]]]]],
            'Пароль' => 'PRIVATE-PASSWORD', 'token' => 'PRIVATE-TOKEN'];
        $safe = SbisLogPayload::redact($response);
        $json = json_encode($safe, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('PRIVATE', $json);
        $this->assertStringNotContainsString('https://private', $json);
        $this->assertSame('Отправить', $safe['Этап'][0]['Действие'][0]['Название']);
        $this->assertSame(12, $safe['Этап'][0]['Вложение'][0]['Файл']['ДвоичныеДанные']['length']);
    }
}
