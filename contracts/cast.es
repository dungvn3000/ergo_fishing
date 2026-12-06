// Cast box: a matched line holding the top prize (bait + the house's share).
// R4 = commitment (blake2b256(secret)), R5 = castEnd (Int), R6 = playerPk (SigmaProp), R7 = saltHash, R8 = bait (Long).
// Constants: revealWindow, revealedHash (blake2b256 of the Revealed ergoTree).
{
  val castEnd = SELF.R5[Int].get
  val playerPk = SELF.R6[SigmaProp].get
  val i = INPUTS.indexOf(SELF, 0)

  // Reveal: anyone holding the secret, only after castEnd (an early secret would let players pick salts) and before
  // castEnd + revealWindow. The output at this input's index is a Revealed box: same value, secret instead of commitment.
  val revealed = HEIGHT > castEnd && HEIGHT <= castEnd + revealWindow && OUTPUTS.size > i && {
    val r = OUTPUTS(i)
    blake2b256(r.propositionBytes) == revealedHash &&
    r.value == SELF.value &&
    blake2b256(r.R4[Coll[Byte]].getOrElse(Coll[Byte]())) == SELF.R4[Coll[Byte]].get &&
    r.R5[Int].getOrElse(-1) == castEnd &&
    r.R6[SigmaProp].isDefined && r.R6[SigmaProp].get == playerPk &&
    r.R7[Coll[Byte]].getOrElse(Coll[Byte]()) == SELF.R7[Coll[Byte]].get &&
    r.R8[Long].getOrElse(-1L) == SELF.R8[Long].get
  }

  // The house did not reveal in time: the player takes the whole box (the bait's top prize).
  sigmaProp(revealed) || (sigmaProp(HEIGHT > castEnd + revealWindow) && playerPk)
}
