// Bait box: the player's bait, waiting for the house to match it.
// R4 = playerPk (SigmaProp), R5 = saltHash (blake2b256(salt), 32 bytes). bait = SELF.value: 1, 2, 3 or 5 units
// (0.01 / 0.02 / 0.03 / 0.05 ERG); a bigger bait opens a bigger fish. Constants: housePk, unit, maxWait, castHash.
{
  val playerPk = SELF.R4[SigmaProp].get
  val bait = SELF.value
  val i = INPUTS.indexOf(SELF, 0)
  // the line's top prize, in tenths of the bait: its biggest fish (ro 0.015, chep 0.034, hoi 0.06, rong 0.5 ERG)
  val top10 = if (bait == unit) 15L else if (bait == 2L * unit) 17L else if (bait == 3L * unit) 20L else if (bait == 5L * unit) 100L else 0L

  // Match: the output at this input's index is a Cast holding the bait's top prize, for this player, salt and bait.
  // The house picks the commitment: the salt is only a hash here, so it cannot know the result.
  val matched = top10 > 0L && OUTPUTS.size > i && {
    val cast = OUTPUTS(i)
    val castEnd = cast.R5[Int].getOrElse(-1)
    blake2b256(cast.propositionBytes) == castHash &&
    cast.value == bait * top10 / 10L &&
    cast.R4[Coll[Byte]].getOrElse(Coll[Byte]()).size == 32 &&
    castEnd >= HEIGHT && castEnd <= HEIGHT + maxWait &&
    cast.R6[SigmaProp].isDefined && cast.R6[SigmaProp].get == playerPk &&
    cast.R7[Coll[Byte]].getOrElse(Coll[Byte]()) == SELF.R5[Coll[Byte]].get &&
    cast.R8[Long].getOrElse(0L) == bait
  }

  // A matching tx needs the house key; anything else is the player's (cancel, any time before it is matched).
  // if/else, not `playerPk || (housePk && matched)`: a match then needs one signature, not an OR proof that
  // Fleet's single-key prover (ergo_php) cannot make. The player cannot use the match path without the house key.
  if (matched) housePk else playerPk
}
