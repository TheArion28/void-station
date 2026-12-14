# Modele FINAL : etat = fonction pure de (batterie au debut de la panne, debut, fin, instant now, extracteur voulu).
# Aucun etat intermediaire n'est persiste : on rejoue les pas entiers depuis le debut de la panne (au plus 18 pas).
COMMAND, SURVIVAL, EXTRACTOR, LIGHTING = 8, 5, 12, 3
NOMINAL, DEGRADED = 30, 15
CAP, MAXC, MAXD, DT = 1800, 10, 10, 10          # batterie en UP.minute (30 UE = 1800)
TICK = 600

def step(battery, production, wanted):
    base = COMMAND + SURVIVAL
    x = EXTRACTOR if wanted else 0
    drawable = min(MAXD * DT, battery)
    supply = production * DT + drawable
    lighting = supply >= (base + x + LIGHTING) * DT
    extractor = wanted and supply >= (base + x + (LIGHTING if lighting else 0)) * DT
    demand = base + (EXTRACTOR if extractor else 0) + (LIGHTING if lighting else 0)
    discharge = max(0, min(demand * DT - production * DT, drawable))
    charge = max(0, min(production * DT - demand * DT, MAXC * DT, CAP - battery))
    return dict(battery=battery - discharge + charge, extractor=extractor, lighting=lighting, demand=demand)

def recharge_per_minute(wanted):
    """Recharge nominale, en UP.minute par minute : surplus de production, borne a 10 UP."""
    w = COMMAND + SURVIVAL + (EXTRACTOR if wanted else 0) + LIGHTING
    return max(0, min(NOMINAL - w, MAXC))

def replay(start_battery, fault_from, fault_until, now, wanted):
    """Etat a l'instant `now` d'une station dont la batterie valait start_battery au debut de la panne.
    Retourne (batterie, degraded, extracteur, eclairage, demande, pas_delestes[list de debuts])."""
    battery = start_battery
    t = fault_from
    outages = []
    # pas ENTIERS de panne ecoules
    while t + TICK <= min(now, fault_until):
        r = step(battery, DEGRADED, wanted)
        if wanted and not r['extractor']: outages.append(t)
        battery = r['battery']; t += TICK
    degraded = fault_from <= now < fault_until
    if degraded:
        # pas de panne en cours (incomplet) : l'etat affiche est celui que ce pas appliquerait
        r = step(battery, DEGRADED, wanted)
        return dict(battery=battery, degraded=True, extractor=r['extractor'], lighting=r['lighting'], demand=r['demand'], outages=outages)
    # reparation : la batterie se recharge en production nominale depuis fault_until (minutes entieres)
    if now > fault_until:
        mins = (now - fault_until) // 60
        battery = min(CAP, battery + mins * recharge_per_minute(wanted))
    r = step(battery, NOMINAL, wanted)
    return dict(battery=battery, degraded=False, extractor=r['extractor'], lighting=r['lighting'], demand=r['demand'], outages=outages)
