"use strict";
const form = document.querySelector("#booking");
if (form) {
  const category = form.querySelector("#category");
  function showQuestions() {
    for (const group of form.querySelectorAll("[data-branch]")) {
      const active = group.dataset.branch === category.value;
      group.hidden = !active;
      const select = group.querySelector("select");
      select.disabled = !active;
      select.required = active;
    }
  }
  if (category) {
    const preview = form.querySelector("#compiled-preview");
    function updatePreview() {
      const selected = form.querySelector("[data-branch]:not([hidden])");
      const answer = selected?.querySelector("select").value;
      const notes = form.elements.problem.value.trim();
      const parts = [];
      if (selected && answer) {
        const title = category.selectedOptions[0].textContent;
        parts.push(title + ". " + selected.firstChild.textContent.trim() + " " + answer);
        if (form.elements.started.value.trim()) parts.push("Басталуы: " + form.elements.started.value.trim());
        if (form.elements.tried.value.trim()) parts.push("Жасалған әрекет: " + form.elements.tried.value.trim());
      }
      form.querySelector("#compiled-text").textContent = notes || parts.join("\n");
      preview.hidden = !notes && !parts.length;
    }
    category.addEventListener("change", () => { showQuestions(); updatePreview(); });
    form.addEventListener("input", updatePreview);
    showQuestions();
    updatePreview();
  }
  function showCourier() {
    const courier = form.elements.delivery_method.value === "courier";
    const group = form.querySelector("#courier-fields");
    group.hidden = !courier;
    for (const input of group.querySelectorAll("input")) {
      input.disabled = !courier;
      input.required = courier && input.name !== "courier_note";
    }
  }
  for (const method of form.querySelectorAll("[name=delivery_method]")) {
    method.addEventListener("change", showCourier);
  }
  showCourier();
  const date = form.querySelector("#booking-date");
  const slots = form.querySelector("#slots");
  const submit = form.querySelector("#save-booking");
  let requestNumber = 0;
  date.addEventListener("change", async () => {
    const current = ++requestNumber;
    slots.textContent = "Бос уақыттар жүктелуде…";
    submit.disabled = true;
    const url = new URL("client_service.php", location.href);
    url.searchParams.set("slots", "1");
    url.searchParams.set("date", date.value);
    if (Number(slots.dataset.request)) url.searchParams.set("id", slots.dataset.request);
    try {
      const response = await fetch(url, {credentials: "same-origin", cache: "no-store"});
      const data = await response.json();
      if (current !== requestNumber) return;
      if (!response.ok || !Array.isArray(data.slots)) {
        throw new Error(data.error || "Бос уақыттар жүктелмеді.");
      }
      slots.replaceChildren();
      for (const time of data.slots) {
        const label = document.createElement("label");
        label.className = "slot";
        const radio = document.createElement("input");
        Object.assign(radio, {name: "slot_time", type: "radio", value: time, required: true});
        const badge = document.createElement("span");
        badge.textContent = time;
        label.append(radio, badge);
        slots.append(label);
      }
      if (!data.slots.length) slots.textContent = "Бұл күнге бос уақыт жоқ. Басқа күнді таңдаңыз.";
      submit.disabled = !data.slots.length;
    } catch (error) {
      if (current === requestNumber) {
        slots.textContent = "Бос уақыттарды жүктеу мүмкін болмады. Күнді қайта таңдаңыз немесе бетті жаңартыңыз.";
      }
    }
  });
}
const token = document.querySelector("#qr-value");
if (token) {
  const print = document.querySelector("#print-qr");
  print.hidden = false;
  print.addEventListener("click", () => window.print());
  const canvas = document.querySelector("#ticket-qr");
  if (typeof qrcodegen !== "undefined") {
    const symbol = qrcodegen.QrCode.encodeText(token.value, qrcodegen.QrCode.Ecc.MEDIUM);
    const padding = 4;
    const scale = 8;
    canvas.width = canvas.height = (symbol.size + padding * 2) * scale;
    const ctx = canvas.getContext("2d");
    ctx.fillStyle = "#fff";
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.fillStyle = "#101828";
    for (let y = 0; y < symbol.size; y++) {
      for (let x = 0; x < symbol.size; x++) {
        if (symbol.getModule(x, y)) ctx.fillRect((x + padding) * scale, (y + padding) * scale, scale, scale);
      }
    }
    canvas.hidden = false;
  }
  const copy = document.querySelector("#copy-qr");
  copy.hidden = false;
  copy.addEventListener("click", async () => {
    token.select();
    try {
      if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(token.value);
      else if (!document.execCommand("copy")) throw new Error();
      copy.textContent = "Көшірілді";
    } catch {
      copy.textContent = "Белгіленген кодты көшіріңіз";
    }
  });
}
