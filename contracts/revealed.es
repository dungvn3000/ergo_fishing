// Revealed box: the secret is public, the result is decided by the player's salt.
// R4 = secret, R5 = castEnd (Int), R6 = playerPk (SigmaProp), R7 = saltHash, R8 = bait (Long). Value = the bait's top prize.
// Context var 0 = salt. Constants: housePk, revealWindow, claimWindow, claimFee, unit.
{
  val secret = SELF.R4[Coll[Byte]].get
  val castEnd = SELF.R5[Int].get
  val playerPk = SELF.R6[SigmaProp].get
  val bait = SELF.R8[Long].get
  // tier 0..3 for baits of 1, 2, 3, 5 units (Cast only holds those)
  val t = if (bait == unit) 0 else if (bait == 2L * unit) 1 else if (bait == 3L * unit) 2 else 3
  val claimEnd = castEnd + revealWindow + claimWindow

  val salt = getVar[Coll[Byte]](0).getOrElse(Coll[Byte]())
  val saltOk = blake2b256(salt) == SELF.R7[Coll[Byte]].get

  // roll = first 2 bytes of blake2b256(secret ++ salt), unsigned, in 0..65535
  val h = blake2b256(secret ++ salt)
  val b0 = h(0).toInt
  val b1 = h(1).toInt
  val roll = (if (b0 < 0) b0 + 256 else b0) * 256 + (if (b1 < 0) b1 + 256 else b1)
  // Per tier, cumulative cuts out of 65536 for rong, hoi, chep, ro; 0-wide = that fish does not bite this bait. A bigger
  // bait keeps the smaller fish. RTP 96.5% for every bait (see DESIGN.md).
  val cuts = Coll(0, 0, 0, 42160, 0, 0, 34337, 40829, 0, 26443, 32784, 39125, 4047, 14494, 24941, 35388)
  // Each fish has a fixed prize, whatever the bait, in tenths of a unit: rong 0.5, hoi 0.06, chep 0.034, ro 0.015 ERG
  val p10 = if (roll < cuts(4 * t)) 500L else if (roll < cuts(4 * t + 1)) 60L else if (roll < cuts(4 * t + 2)) 34L
    else if (roll < cuts(4 * t + 3)) 15L else 0L
  val prize = unit * p10 / 10L

  // Claim: anyone with the salt, one Revealed per tx (INPUTS(0)), so two boxes can never share one house output.
  // OUTPUTS(0) pays the player (the claim fee comes out of the prize), OUTPUTS(1) the rest to the house.
  val claimed = saltOk && prize > 0L && HEIGHT <= claimEnd && INPUTS(0).id == SELF.id &&
    OUTPUTS(0).propositionBytes == playerPk.propBytes && OUTPUTS(0).value >= prize - claimFee &&
    (prize == SELF.value ||
      (OUTPUTS.size > 1 && OUTPUTS(1).propositionBytes == housePk.propBytes && OUTPUTS(1).value >= SELF.value - prize))

  // The house takes a line the salt proves lost, or any line left unclaimed after claimEnd.
  sigmaProp(claimed) || (housePk && sigmaProp((saltOk && prize == 0L) || HEIGHT > claimEnd))
}
