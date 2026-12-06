<?php

use App\Libraries\Notifier;
use CodeIgniter\Test\CIUnitTestCase;

/** When fishing:run mails the operator: at once, then every REPEAT while the problem lasts, at once again after it cleared. */
final class NotifierTest extends CIUnitTestCase
{
    public function testDue(): void
    {
        $s = [];
        $this->assertFalse(Notifier::due($s, 'late', false, 1000));
        $this->assertTrue(Notifier::due($s, 'late', true, 1000));
        $this->assertFalse(Notifier::due($s, 'late', true, 1000 + Notifier::REPEAT - 1));
        $this->assertTrue(Notifier::due($s, 'late', true, 1000 + Notifier::REPEAT));
        $this->assertFalse(Notifier::due($s, 'failing', false, 5000), 'kinds are separate');
        $this->assertFalse(Notifier::due($s, 'late', false, 5000));
        $this->assertTrue(Notifier::due($s, 'late', true, 5001), 'mails at once after the problem cleared');
    }
}
