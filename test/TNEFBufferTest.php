<?php

use PHPUnit\Framework\TestCase;
use TNEFDecoder\TNEFBuffer;


class TNEFBufferTest extends TestCase
{
   public function testNegativeNumberOfBytesReadsNothing()
   {
      $buffer = new TNEFBuffer('abcdef');
      $buffer->getBytes(2);

      $this->assertNull($buffer->getBytes(-1));
      $this->assertSame(0, $buffer->getRemainingBytes());
      $this->assertNull($buffer->getBytes(1));
   }
}
