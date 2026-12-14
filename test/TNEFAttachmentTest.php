<?php

use PHPUnit\Framework\TestCase;
use TNEFDecoder\TNEFAttachment;
use TNEFDecoder\TNEFDecodeBudget;
use TNEFDecoder\TNEFFileBase;
use TNEFDecoder\TNEFFileRTF;
use TNEFDecoder\TNEFvCard;


class TNEFAttachmentTest extends TestCase
{
   const SIGNATURE = 0x223e9f78;
   const LVL_MESSAGE = 0x01;
   const LVL_ATTACHMENT = 0x02;
   const AFILENAME = 0x00018010;
   const AMCLASS = 0x00078008;
   const ARENDDATA = 0x00069002;
   const AMAPIPROPS = 0x00069003;
   const AMAPIATTRS = 0x00069005;
   const MAPI_INT = 0x0003;
   const MAPI_BINARY = 0x0102;
   const MAPI_OBJECT = 0x000d;
   const MAPI_STRING = 0x001e;
   const MAPI_MV_FLAG = 0x1000;
   const MAPI_BODY = 0x1000;
   const MAPI_ATTACH_DATA = 0x3701;
   const MAPI_RTF_COMPRESSED = 0x1009;
   const CRTF_COMPRESSED = 0x75465a4c;

    /**
     * Test decoding winmail.dat file from filesystem
     */
    public function testDecode3()
    {
        $buffer = file_get_contents(dirname(__FILE__) . "/testfiles/two-files.tnef");

        $attachment = new TNEFAttachment();
        $attachment->decodeTnef($buffer);
        $files = $attachment->getFiles();

        $this->assertEquals(2, count($files));
        $this->assertEquals("AUTHORS", $files[0]->getName());
        $this->assertEquals("README", $files[1]->getName());
    }

   /**
    * @dataProvider tnefFileProvider
    */
   public function testDecodeAuto($tnefFile, $listFile, $nestedListFile) {
      $buffer = file_get_contents($tnefFile);
      $attachment = new TNEFAttachment(false, true);

      if ($listFile === null) {
         $this->expectExceptionMessage('Checksums do not match');
      }
      $attachment->decodeTnef($buffer);

      $list = $this->readList($listFile);
      $decodedFiles = array_map(function($file) {return [$file->getName(), md5($file->getContent())];}, $attachment->getFiles());

      $this->assertEquals($list, $decodedFiles);

      if ($nestedListFile === null) {
         return;
      }

      $list = $this->readList($nestedListFile);
      $decodedFiles = array_map(function($file) {return [$file->getName(), md5($file->getContent())];}, $attachment->getFilesNested());

      $this->assertEquals($list, $decodedFiles);
   }

   public static function tnefFileProvider() {
      $tnefFiles = glob(dirname(__FILE__) . "/testfiles/*.tnef");
      $result = [];
      foreach ($tnefFiles as $tnefFile) {
         $pathinfo = pathinfo($tnefFile);
         $listFile = $pathinfo['dirname'] . '/' . $pathinfo['filename'] . '.list';
         $nestedListFile = $pathinfo['dirname'] . '/' . $pathinfo['filename'] . '.nested.list';

         $result[] = [
            $tnefFile,
            file_exists($listFile) ? $listFile : null,
            file_exists($nestedListFile) ? $nestedListFile : null,
         ];
      }

      return $result;
   }

   public function testMultivalueCountIsLimitedByData()
   {
      $buffer = self::tnef(
         self::tnefAttribute(self::LVL_ATTACHMENT, self::AMAPIATTRS,
            pack('V', 1) . pack('v', self::MAPI_INT | self::MAPI_MV_FLAG) . pack('v', 0x0001) . pack('V', 0x0FFFFFFF))
         . self::fileAttributes('after.txt'));

      $start = microtime(true);
      $attachment = new TNEFAttachment();
      $attachment->decodeTnef($buffer);

      $this->assertLessThan(1, microtime(true) - $start);
      $this->assertSame(['after.txt'], self::names($attachment->getFiles()));
   }

   public function testNestingDepthIsLimited()
   {
      $buffer = self::tnef(self::fileAttributes('deepest.txt'));
      for ($cnt = 0; $cnt < 1000; $cnt++)
         $buffer = self::tnef(self::nestedAttachment($buffer));

      // the peak of this decode alone can only be measured where it can be reset (PHP 8.2+),
      // elsewhere the depth assertion below bounds the number of nested copies
      $can_measure_peak = function_exists('memory_reset_peak_usage');
      if ($can_measure_peak)
         memory_reset_peak_usage();
      $usage_before = memory_get_usage();
      $attachment = new TNEFAttachment();
      $attachment->decodeTnef($buffer);

      if ($can_measure_peak)
         $this->assertLessThan($usage_before + 10 * 1024 * 1024, memory_get_peak_usage());
      $depth = 0;
      $nested = $attachment;
      while (count($nested->getAttachments()) > 0)
      {
         $this->assertCount(1, $nested->getAttachments());
         $nested = $nested->getAttachments()[0];
         $depth++;
      }
      $this->assertSame(TNEFAttachment::MAX_NESTING_DEPTH, $depth);
      $this->assertSame([], $attachment->getFilesNested());
   }

   public function testFileAtMaxNestingDepthIsReturned()
   {
      $buffer = self::tnef(self::fileAttributes('deepest.txt'));
      for ($cnt = 0; $cnt < TNEFAttachment::MAX_NESTING_DEPTH; $cnt++)
         $buffer = self::tnef(self::nestedAttachment($buffer));

      $attachment = new TNEFAttachment();
      $attachment->decodeTnef($buffer);
      $too_deep = new TNEFAttachment();
      $too_deep->decodeTnef(self::tnef(self::nestedAttachment($buffer)));

      $this->assertSame(['deepest.txt'], self::names($attachment->getFilesNested()));
      $this->assertSame([], $too_deep->getFilesNested());
   }

   public function testNestedFilesDoNotDuplicateParentFiles()
   {
      $buffer = self::tnef(
         self::fileAttributes('a.txt')
         . self::fileAttributes('b.txt')
         . self::nestedAttachment(self::tnef(self::fileAttributes('n0.txt')))
         . self::nestedAttachment(self::tnef(self::fileAttributes('n1.txt')))
         . self::nestedAttachment(self::tnef(
            self::fileAttributes('n2.txt')
            . self::nestedAttachment(self::tnef(self::fileAttributes('deep.txt'))))));

      $attachment = new TNEFAttachment();
      $attachment->decodeTnef($buffer);

      $this->assertSame(['a.txt', 'b.txt'], self::names($attachment->getFiles()));
      $this->assertSame(['a.txt', 'b.txt', 'n0.txt', 'n1.txt', 'n2.txt', 'deep.txt'], self::names($attachment->getFilesNested()));
   }

   public function testNumberOfFilesIsLimited()
   {
      $attributes = '';
      for ($cnt = 0; $cnt < 5000; $cnt++)
         $attributes .= self::fileAttributes("f$cnt.txt");

      $attachment = new TNEFAttachment();
      $attachment->decodeTnef(self::tnef($attributes));

      $files = $attachment->getFiles();
      $this->assertCount(1000, $files);
      // attributes of skipped attachments must not overwrite the last kept file
      $this->assertSame('f999.txt', $files[999]->getName());
      $this->assertCount(1000, $attachment->getFilesNested());
   }

   public function testItemLimitIsSharedWithNestedAttachments()
   {
      $own = '';
      for ($cnt = 0; $cnt < 600; $cnt++)
         $own .= self::fileAttributes("own$cnt.txt");
      $nested = '';
      for ($cnt = 0; $cnt < 600; $cnt++)
         $nested .= self::fileAttributes("nested$cnt.txt");

      $attachment = new TNEFAttachment();
      $attachment->decodeTnef(self::tnef($own . self::nestedAttachment(self::tnef($nested))));

      // 600 own files + 1 nested attachment + 399 nested files
      $this->assertCount(600, $attachment->getFiles());
      $this->assertCount(1, $attachment->getAttachments());
      $this->assertCount(399, $attachment->getAttachments()[0]->getFiles());
      $this->assertCount(999, $attachment->getFilesNested());
   }

   public function testNumberOfBodyElementsIsLimited()
   {
      $props = '';
      for ($cnt = 0; $cnt < 1500; $cnt++)
         $props .= pack('v', self::MAPI_STRING) . pack('v', self::MAPI_BODY) . pack('V', 1) . pack('V', 2) . "x\0\0\0";

      $attachment = new TNEFAttachment();
      $attachment->decodeTnef(self::tnef(self::tnefAttribute(self::LVL_MESSAGE, self::AMAPIPROPS, pack('V', 1500) . $props)));

      $this->assertCount(1000, $attachment->getBodyElements());
      $this->assertSame('x', $attachment->getBodyElements()[0]['stream']);
   }

   public function testVCardIsLimited()
   {
      $contact = self::tnefAttribute(self::LVL_MESSAGE, self::AMCLASS, "IPM.Contact\0")
         . self::tnefAttribute(self::LVL_ATTACHMENT, self::AFILENAME, "contact.vcf\0");

      $within = self::decodeAfterFiles(TNEFDecodeBudget::MAX_ITEMS - 1, $contact);
      $refused = self::decodeAfterFiles(TNEFDecodeBudget::MAX_ITEMS, $contact);

      $this->assertCount(TNEFDecodeBudget::MAX_ITEMS, $within->getFiles());
      $this->assertInstanceOf(TNEFvCard::class, $within->getFiles()[TNEFDecodeBudget::MAX_ITEMS - 1]);
      $files = $refused->getFiles();
      $this->assertCount(TNEFDecodeBudget::MAX_ITEMS, $files);
      // attributes of the skipped vCard must not overwrite the last kept file
      $this->assertSame('f999.txt', $files[TNEFDecodeBudget::MAX_ITEMS - 1]->getName());
   }

   public function testCompressedRtfFileIsLimited()
   {
      $data = self::compressedRtf(100, "\x00abcdefgh");
      $padding = str_repeat("\0", (4 - strlen($data) % 4) % 4);
      $rtf = self::tnefAttribute(self::LVL_MESSAGE, self::AMAPIPROPS,
         pack('V', 1) . pack('v', self::MAPI_BINARY) . pack('v', self::MAPI_RTF_COMPRESSED)
         . pack('V', 1) . pack('V', strlen($data)) . $data . $padding);

      $within = self::decodeAfterFiles(TNEFDecodeBudget::MAX_ITEMS - 1, $rtf);
      $refused = self::decodeAfterFiles(TNEFDecodeBudget::MAX_ITEMS, $rtf);

      $this->assertCount(TNEFDecodeBudget::MAX_ITEMS, $within->getFiles());
      $this->assertInstanceOf(TNEFFileRTF::class, $within->getFiles()[TNEFDecodeBudget::MAX_ITEMS - 1]);
      $this->assertSame('abcdefgh', $within->getFiles()[TNEFDecodeBudget::MAX_ITEMS - 1]->getContent());
      $this->assertCount(TNEFDecodeBudget::MAX_ITEMS, $refused->getFiles());
      $this->assertNotInstanceOf(TNEFFileRTF::class, $refused->getFiles()[TNEFDecodeBudget::MAX_ITEMS - 1]);
   }

   public function testNestedAttachmentIsLimited()
   {
      $nested = self::nestedAttachment(self::tnef(self::fileAttributes('nested.txt')));

      $within = self::decodeAfterFiles(TNEFDecodeBudget::MAX_ITEMS - 1, $nested);
      $refused = self::decodeAfterFiles(TNEFDecodeBudget::MAX_ITEMS, $nested);

      // the nested attachment takes the last item, its file gets none
      $this->assertCount(1, $within->getAttachments());
      $this->assertSame([], $within->getAttachments()[0]->getFiles());
      $this->assertSame([], $refused->getAttachments());
   }

   public function testTruncatedAttributeHeaderIsIgnored()
   {
      $headers = [
         "\x02\x00\x00",                              // attribute id cut short
         "\x02" . pack('V', self::AFILENAME) . "\x00",  // length cut short
      ];

      foreach ($headers as $header)
      {
         $attachment = new TNEFAttachment();
         $attachment->decodeTnef(self::tnef($header));

         $this->assertSame([], $attachment->getFiles());
      }
   }

   public function testTruncatedCompressedRtfStopsAtEndOfData()
   {
      // the control byte announces a 2-byte token but only 1 byte follows
      $rtf = self::newRtf(self::compressedRtf(100, "\x01\x00"));

      $this->assertSame('', $rtf->getContent());
   }

   public function testCompressedRtfStopsAtDeclaredRawSize()
   {
      // 8 literal bytes, then a 17-byte reference to the start of the preloaded dictionary
      $payload = "\x00abcdefgh" . "\x01" . pack('n', 15);

      $this->assertSame('abcdefgh{\\rtf1\\ansi\\mac\\d', self::newRtf(self::compressedRtf(100, $payload))->getContent());
      $this->assertSame('abcde', self::newRtf(self::compressedRtf(5, $payload))->getContent());
      $this->assertSame('abcdefgh{\\', self::newRtf(self::compressedRtf(10, $payload))->getContent());
   }

   public function testCompressedRtfOutputIsLimitedByBudget()
   {
      $payload = "\x00abcdefgh" . "\x01" . pack('n', 15);
      $budget = new TNEFDecodeBudget(TNEFDecodeBudget::MAX_ITEMS, 30);

      $first = self::newRtf(self::compressedRtf(100, $payload), $budget);
      $second = self::newRtf(self::compressedRtf(100, $payload), $budget);
      $third = self::newRtf(self::compressedRtf(100, $payload), $budget);

      $this->assertSame(25, strlen($first->getContent()));
      $this->assertSame('abcde', $second->getContent());
      $this->assertSame('', $third->getContent());
   }

   /**
    * Decodes a TNEF stream with the given number of files followed by the given attributes.
    */
   private static function decodeAfterFiles($num_files, $attributes)
   {
      $files = '';
      for ($cnt = 0; $cnt < $num_files; $cnt++)
         $files .= self::fileAttributes("f$cnt.txt");

      $attachment = new TNEFAttachment();
      $attachment->decodeTnef(self::tnef($files . $attributes));

      return $attachment;
   }

   /**
    * Builds a compressed RTF stream: header with the declared raw size and the payload.
    */
   private static function compressedRtf($raw_size, $payload)
   {
      return pack('V', strlen($payload) + 12) . pack('V', $raw_size) . pack('V', self::CRTF_COMPRESSED) . pack('V', 0) . $payload;
   }

   /**
    * @param TNEFDecodeBudget|null $budget
    * @return TNEFFileRTF
    */
   private static function newRtf($data, $budget = null)
   {
      class_exists(TNEFAttachment::class); // loads the decoder functions and constants

      return new TNEFFileRTF(false, $data, $budget);
   }

   /**
    * Builds a TNEF stream: signature, key and the given attributes.
    */
   private static function tnef($attributes)
   {
      return pack('V', self::SIGNATURE) . pack('v', 0) . $attributes;
   }

   /**
    * Builds one TNEF attribute: level, id, length, data and checksum.
    */
   private static function tnefAttribute($level, $id, $data)
   {
      return chr($level) . pack('V', $id) . pack('V', strlen($data)) . $data
         . pack('v', array_sum(unpack('C*', $data)) & 0xFFFF);
   }

   /**
    * Builds the attributes of one attached file with the given name.
    */
   private static function fileAttributes($name)
   {
      return self::tnefAttribute(self::LVL_ATTACHMENT, self::ARENDDATA, str_repeat("\0", 14))
         . self::tnefAttribute(self::LVL_ATTACHMENT, self::AFILENAME, "$name\0");
   }

   /**
    * Builds a MAPI attribute holding the given TNEF stream as a nested attachment.
    */
   private static function nestedAttachment($tnef)
   {
      $value = str_repeat("\0", 16) . $tnef;
      $padding = str_repeat("\0", (4 - strlen($value) % 4) % 4);
      $props = pack('V', 1) . pack('v', self::MAPI_OBJECT) . pack('v', self::MAPI_ATTACH_DATA)
         . pack('V', 1) . pack('V', strlen($value)) . $value . $padding;

      return self::tnefAttribute(self::LVL_ATTACHMENT, self::AMAPIATTRS, $props);
   }

   /**
    * @param TNEFFileBase[] $files
    * @return string[]
    */
   private static function names(array $files)
   {
      return array_map(function ($file) { return $file->getName(); }, $files);
   }

   private function readList(string $filename): array
   {
      $arr = [];
      $handle = fopen($filename, 'r');
      while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
         $arr[] = $data;
      }
      fclose($handle);

      return $arr;
   }
}
