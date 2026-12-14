<?php namespace TNEFDecoder;

/**
  * SquirrelMail TNEF Decoder Plugin
  *
  * Copyright (c) 2010- Paul Lesniewski <paul@squirrelmail.org>
  * Copyright (c) 2003  Bernd Wiegmann <bernd@wib-software.de>
  * Copyright (c) 2002  Graham Norburys <gnorbury@bondcar.com>
  *
  * Licensed under the GNU GPL. For full terms see the file COPYING.
  *
  * @package plugins
  * @subpackage tnef_decoder
  *
  */

/**
  * Limits the number of items and the amount of decompressed RTF a single
  * decode may create.
  *
  * One instance is shared by a top-level TNEFAttachment and all of its
  * nested attachments, so the limits apply to the whole decoded tree.
  * The budget belongs to the top-level TNEFAttachment instance, not to one
  * decodeTnef() call, so a reused instance shares what is left of it.
  * Files, body elements and nested attachments each take one item.
  * Compressed RTF files take the bytes they decompress.
  *
  * @see TNEFAttachment
  * @see TNEFFileRTF
  *
  * @internal
  */
class TNEFDecodeBudget
{
   const MAX_ITEMS = 1000;
   const MAX_RTF_BYTES = 67108864; // 64 MiB

   private $remaining;
   private $remaining_rtf_bytes;

   function __construct($max_items = self::MAX_ITEMS, $max_rtf_bytes = self::MAX_RTF_BYTES)
   {
      $this->remaining = $max_items;
      $this->remaining_rtf_bytes = $max_rtf_bytes;
   }

   /**
    * Takes one item from the budget.
    *
    * @return boolean TRUE if the item may be created, FALSE when the budget is used up
    */
   function take()
   {
      if ($this->remaining <= 0)
         return false;

      $this->remaining--;
      return true;
   }

   /**
    * @return int The number of decompressed RTF bytes that may still be produced
    */
   function getRemainingRtfBytes()
   {
      return max(0, $this->remaining_rtf_bytes);
   }

   /**
    * Records decompressed RTF bytes as used.
    *
    * @param int $count The number of bytes produced
    */
   function useRtfBytes($count)
   {
      $this->remaining_rtf_bytes -= $count;
   }
}
