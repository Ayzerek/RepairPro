import 'package:flutter/material.dart';

import 'design.dart';
import 'request.dart';
import 'store.dart';

class DetailsScreen extends StatefulWidget {
  const DetailsScreen(this.store, this.id, {super.key});
  final RepairStore store;
  final int id;
  @override
  State<DetailsScreen> createState() => _DetailsState();
}

class _DetailsState extends State<DetailsScreen> {
  late final bool fromServer;
  @override
  void initState() {
    super.initState();
    fromServer = widget.store.online;
  }

  Future<void> remove(RepairRequest r) async {
    final yes = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Өтінімді өшіру керек пе?'),
        content: Text(
          '${r.number} · ${r.device}\nӨшірілген өтінімді қалпына келтіру мүмкін емес.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Бас тарту'),
          ),
          TextButton(
            onPressed: () => Navigator.pop(ctx, true),
            child: const Text('Өшіру'),
          ),
        ],
      ),
    );
    if (yes != true || !mounted) return;
    if (widget.store.online != fromServer) {
      feedback(context, 'Сессия аяқталды. Профиль арқылы қайта кіріңіз.');
      return;
    }
    try {
      await widget.store.remove(r.id);
      if (!mounted) return;
      feedback(context, 'Өтінім өшірілді.');
      Navigator.pop(context);
    } catch (e) {
      if (mounted)
        feedback(
          context,
          e is StoreError ? e.message : 'Өтінімді өшіру мүмкін болмады.',
        );
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: widget.store,
        builder: (context, _) {
          final r = widget.store.online == fromServer
              ? widget.store.requests
                  .where((e) => e.id == widget.id)
                  .firstOrNull
              : null;
          return Scaffold(
            appBar: AppBar(title: const Text('Өтінім карточкасы')),
            body: r == null
                ? const PageBody(children: [EmptyList('Өтінім қолжетімсіз.')])
                : PageBody(
                    children: [
                      Container(
                        decoration: panel,
                        padding: const EdgeInsets.all(18),
                        child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Wrap(
                                  spacing: 12,
                                  runSpacing: 6,
                                  crossAxisAlignment: WrapCrossAlignment.center,
                                  children: [
                                    Text(r.number,
                                        style: meta.copyWith(
                                            fontWeight: FontWeight.w700,
                                            letterSpacing: .7)),
                                    StatusLabel(r)
                                  ]),
                              const SizedBox(height: 10),
                              Text(r.device, style: headline),
                              const SizedBox(height: 15),
                              const Text('Ақау сипаттамасы',
                                  style: sectionTitle),
                              const SizedBox(height: 5),
                              Text(r.problem,
                                  style: const TextStyle(
                                      fontSize: 15, height: 1.45, color: ink)),
                            ]),
                      ),
                      const SizedBox(height: 12),
                      _ProgressTracker(r),
                      const SizedBox(height: 12),
                      Container(
                        decoration: panel,
                        padding: const EdgeInsets.symmetric(
                          horizontal: 16,
                          vertical: 4,
                        ),
                        child: Column(
                          children: [
                            _Line(
                              Icons.calendar_today_outlined,
                              'Әкелу күні',
                              r.bringDate == null
                                  ? 'Белгіленбеген'
                                  : displayDate(r.bringDate!),
                            ),
                            const Divider(height: 1, color: edge),
                            _Line(
                              Icons.payments_outlined,
                              'Келісілген баға',
                              r.price == 0
                                  ? 'Келісілмеген'
                                  : '${r.price.toStringAsFixed(r.price == r.price.round() ? 0 : 2)} тг',
                            ),
                            const Divider(height: 1, color: edge),
                            _Line(
                              Icons.schedule,
                              'Тіркелген күні',
                              displayDate(r.created),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 22),
                      if (r.editable) ...[
                        FilledButton.icon(
                          onPressed: widget.store.busy
                              ? null
                              : () => Navigator.push(
                                    context,
                                    MaterialPageRoute<void>(
                                      builder: (_) =>
                                          FormScreen(widget.store, existing: r),
                                    ),
                                  ),
                          icon: const Icon(Icons.edit_outlined),
                          label: const Text('Өңдеу'),
                        ),
                        const SizedBox(height: 8),
                        TextButton.icon(
                          onPressed: widget.store.busy ? null : () => remove(r),
                          icon: const Icon(Icons.delete_outline),
                          label: const Text('Өтінімді өшіру'),
                        ),
                      ] else
                        const Text(
                          'Бұл өтінімді өңдеу және өшіру қолжетімсіз.',
                          style: meta,
                        ),
                    ],
                  ),
          );
        },
      );
}

class _Line extends StatelessWidget {
  const _Line(this.icon, this.title, this.value);
  final IconData icon;
  final String title, value;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 13),
        child: Row(
          children: [
            Icon(icon, size: 20, color: teal),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(title, style: meta),
                  Text(
                    value,
                    style: const TextStyle(
                        fontWeight: FontWeight.w600, color: ink),
                  ),
                ],
              ),
            ),
          ],
        ),
      );
}

class _ProgressTracker extends StatelessWidget {
  const _ProgressTracker(this.request);
  final RepairRequest request;
  static const green = Color(0xFF047857);
  static const icons = [
    Icons.assignment_outlined,
    Icons.local_shipping_outlined,
    Icons.monitor_heart_outlined,
    Icons.build_outlined,
    Icons.task_alt,
  ];

  @override
  Widget build(BuildContext context) {
    final active = request.stage;
    return Container(
      decoration: panel,
      padding: const EdgeInsets.all(16),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        const Text('Жөндеу барысы', style: sectionTitle),
        const SizedBox(height: 15),
        if (active == null)
          Text(
              request.cancelled
                  ? 'Өтінімнің күші жойылды.'
                  : 'Бұл мәртебеге жөндеу кезеңі белгіленбеген.',
              style: meta)
        else
          LayoutBuilder(builder: (context, constraints) {
            final vertical = constraints.maxWidth < 310 ||
                MediaQuery.textScalerOf(context).scale(12) > 15;
            Widget step(RepairStage stage) {
              final done = stage.index < active.index;
              final current = stage == active;
              final finished = done || (current && stage == RepairStage.ready);
              final color = finished
                  ? green
                  : current
                      ? teal
                      : muted;
              final description = finished
                  ? 'Аяқталды'
                  : current
                      ? 'Қазіргі кезең'
                      : 'Кезекте';
              final marker = Container(
                width: 32,
                height: 32,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: finished
                        ? green
                        : current
                            ? teal
                            : const Color(0xFFF1F5F9),
                    border:
                        Border.all(color: finished || current ? color : edge)),
                child: Icon(finished ? Icons.check : icons[stage.index],
                    size: 17,
                    color: finished || current ? Colors.white : muted),
              );
              final title = Text(stage.title,
                  textAlign: vertical ? TextAlign.left : TextAlign.center,
                  style: TextStyle(
                      color: color,
                      fontSize: vertical ? 13 : 11,
                      fontWeight: current || finished
                          ? FontWeight.w700
                          : FontWeight.w500));
              return Semantics(
                  label:
                      '${stage.index + 1}-кезең. ${stage.title}. $description',
                  child: ExcludeSemantics(
                      child: vertical
                          ? Padding(
                              padding: const EdgeInsets.symmetric(vertical: 3),
                              child: Row(children: [
                                marker,
                                const SizedBox(width: 11),
                                Flexible(child: title)
                              ]))
                          : Column(children: [
                              Row(children: [
                                Expanded(
                                    child: Container(
                                        height: 2,
                                        color: stage.index == 0
                                            ? Colors.transparent
                                            : stage.index <= active.index
                                                ? green
                                                : edge)),
                                marker,
                                Expanded(
                                    child: Container(
                                        height: 2,
                                        color: stage == RepairStage.ready
                                            ? Colors.transparent
                                            : done
                                                ? green
                                                : edge))
                              ]),
                              const SizedBox(height: 6),
                              FittedBox(fit: BoxFit.scaleDown, child: title),
                            ])));
            }

            return vertical
                ? Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                        for (final stage in RepairStage.values) step(stage)
                      ])
                : Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    for (final stage in RepairStage.values)
                      Expanded(child: step(stage))
                  ]);
          }),
      ]),
    );
  }
}

class FormScreen extends StatefulWidget {
  const FormScreen(this.store, {super.key, this.existing});
  final RepairStore store;
  final RepairRequest? existing;
  @override
  State<FormScreen> createState() => _FormState();
}

class _FormState extends State<FormScreen> {
  final key = GlobalKey<FormState>();
  late final device = TextEditingController(text: widget.existing?.device);
  late final problem = TextEditingController(text: widget.existing?.problem);
  late DateTime? date = widget.existing?.bringDate;
  late final bool server;
  String? dateError;
  bool saving = false;
  @override
  void initState() {
    super.initState();
    server = widget.store.online;
  }

  @override
  void dispose() {
    device.dispose();
    problem.dispose();
    super.dispose();
  }

  Future<void> pick() async {
    final today = dayOf(DateTime.now());
    final initial =
        date == null || date!.isBefore(today) ? today : dayOf(date!);
    final last = DateTime(initial.year + 10, 12, 31);
    final d = await showDatePicker(
      context: context,
      initialDate: initial,
      firstDate: today,
      lastDate: last,
      helpText: 'Әкелу күнін таңдаңыз',
      confirmText: 'Таңдау',
      cancelText: 'Бас тарту',
    );
    if (mounted && d != null)
      setState(() {
        date = d;
        dateError = null;
      });
  }

  Future<void> submit() async {
    if (saving) return;
    final fieldsOk = key.currentState!.validate();
    final err = validateDate(
      date,
      original: widget.existing?.bringDate,
      editing: widget.existing != null,
    );
    setState(() => dateError = err);
    if (!fieldsOk || err != null) return;
    if (server != widget.store.online) {
      feedback(context, 'Сессия аяқталды. Профиль арқылы қайта кіріңіз.');
      return;
    }
    setState(() => saving = true);
    try {
      await widget.store.save(
        device.text,
        problem.text,
        date,
        id: widget.existing?.id,
      );
      if (!mounted) return;
      feedback(
        context,
        widget.store.online
            ? 'Өтінім RepairPro сайтында сақталды.'
            : (widget.existing == null ? 'Өтінім құрылғыда сақталды.' : 'Өзгерістер құрылғыда сақталды.'),
      );
      Navigator.pop(context);
    } catch (e) {
      if (mounted)
        feedback(
          context,
          e is StoreError ? e.message : 'Өтінімді сақтау мүмкін болмады.',
        );
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('RepairPro')),
        body: Form(
          key: key,
          child: PageBody(
            children: [
              Text(
                widget.existing == null ? 'Жаңа өтінім' : 'Өтінімді өңдеу',
                style: headline,
              ),
              const SizedBox(height: 8),
              const Text(
                'Құрылғыны сипаттап, сервиске әкелетін күнді таңдаңыз.',
                style: meta,
              ),
              const SizedBox(height: 16),
              Container(
                  decoration: panel,
                  padding: const EdgeInsets.all(16),
                  child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        TextFormField(
                          controller: device,
                          validator: validateDevice,
                          enabled: !saving,
                          textInputAction: TextInputAction.next,
                          decoration: const InputDecoration(
                            labelText: 'Құрылғы атауы',
                            hintText: 'Мысалы, Lenovo IdeaPad 5',
                            prefixIcon: Icon(Icons.devices_outlined),
                          ),
                        ),
                        const SizedBox(height: 16),
                        TextFormField(
                          controller: problem,
                          validator: validateProblem,
                          enabled: !saving,
                          minLines: 3,
                          maxLines: 7,
                          decoration: const InputDecoration(
                            labelText: 'Ақау сипаттамасы',
                            alignLabelWithHint: true,
                          ),
                        ),
                        const SizedBox(height: 16),
                        Semantics(
                          button: true,
                          child: InkWell(
                            onTap: saving ? null : pick,
                            child: InputDecorator(
                              decoration: InputDecoration(
                                labelText: 'Әкелу күні',
                                prefixIcon:
                                    const Icon(Icons.calendar_today_outlined),
                                errorText: dateError,
                              ),
                              child: Text(
                                date == null
                                    ? 'Күнді таңдаңыз'
                                    : displayDate(date!),
                              ),
                            ),
                          ),
                        ),
                        const SizedBox(height: 25),
                        FilledButton.icon(
                          onPressed: saving ? null : submit,
                          icon: const Icon(Icons.check),
                          label: Text(saving ? 'Сақталуда…' : 'Сақтау'),
                        ),
                      ])),
            ],
          ),
        ),
      );
}

class ProfileScreen extends StatefulWidget {
  const ProfileScreen(this.store,
      {super.key, this.initialLogin = false, this.openDemo});
  final RepairStore store;
  final bool initialLogin;
  final VoidCallback? openDemo;
  @override
  State<ProfileScreen> createState() => _ProfileState();
}

class _ProfileState extends State<ProfileScreen> {
  final form = GlobalKey<FormState>();
  late final address =
      TextEditingController(text: widget.store.preferredAddress);
  final email = TextEditingController(), password = TextEditingController();
  late bool signing = widget.initialLogin;
  late bool editingAddress = widget.store.preferredAddress.isEmpty;
  String? error;
  @override
  void dispose() {
    address.dispose();
    email.dispose();
    password.dispose();
    super.dispose();
  }

  Future<void> login() async {
    if (!form.currentState!.validate()) return;
    setState(() => error = null);
    try {
      await widget.store.login(address.text, email.text, password.text);
      if (mounted) {
        password.clear();
        setState(() => signing = false);
        feedback(context, 'Кабинет ашылды.');
      }
    } catch (e) {
      if (mounted)
        setState(
          () =>
              error = e is StoreError ? e.message : 'Серверге қосыла алмадық.',
        );
    }
  }

  Widget signInForm(BuildContext context) {
    const slate = Color(0xFF1E293B), navy = Color(0xFF0F172A);
    const light = Color(0xFFF1F5F9), secondary = Color(0xFFCBD5E1);
    const accent = Color(0xFF60A5FA), danger = Color(0xFFFCA5A5);
    final border = OutlineInputBorder(
      borderRadius: BorderRadius.circular(10),
      borderSide: const BorderSide(color: Color(0xFF64748B)),
    );
    final inherited = Theme.of(context);
    final dark = inherited.copyWith(
      colorScheme: const ColorScheme.dark(
          primary: accent, surface: slate, onSurface: light, error: danger),
      textSelectionTheme: const TextSelectionThemeData(
          cursorColor: accent, selectionColor: Color(0xFF345B86)),
      inputDecorationTheme: InputDecorationThemeData(
        filled: true,
        fillColor: slate,
        labelStyle: const TextStyle(color: secondary),
        floatingLabelStyle: const TextStyle(color: light),
        hintStyle: const TextStyle(color: secondary),
        errorStyle: const TextStyle(color: danger),
        errorMaxLines: 3,
        border: border,
        enabledBorder: border,
        focusedBorder: border.copyWith(
            borderSide: const BorderSide(color: accent, width: 2)),
        errorBorder:
            border.copyWith(borderSide: const BorderSide(color: danger)),
        focusedErrorBorder: border.copyWith(
            borderSide: const BorderSide(color: danger, width: 2)),
      ),
    );
    return Container(
      padding: const EdgeInsets.all(18),
      decoration:
          BoxDecoration(color: navy, borderRadius: BorderRadius.circular(16)),
      child: Theme(
          data: dark,
          child: Form(
            key: form,
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const Icon(Icons.handyman, size: 33, color: accent),
                  const SizedBox(height: 8),
                  const Text('Жүйеге кіру',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                          color: light,
                          fontSize: 23,
                          fontWeight: FontWeight.w700)),
                  if (widget.initialLogin)
                    const Padding(
                        padding: EdgeInsets.only(top: 10),
                        child: Text(
                            'Ноутбукпен бір Wi-Fi желісіне қосылып, RepairPro сайтындағы клиент аккаунтыңызбен кіріңіз. Жіберген өтінімдеріңіз сайтта көрінеді.',
                            textAlign: TextAlign.center,
                            style: TextStyle(color: secondary, height: 1.45))),
                  const SizedBox(height: 20),
                  if (!editingAddress)
                    Row(children: [
                      const Icon(Icons.laptop_outlined, color: accent, size: 20),
                      const SizedBox(width: 8),
                      Expanded(child: Text('Ноутбук · ${Uri.tryParse(address.text)?.host ?? ''}',
                          style: const TextStyle(color: light))),
                      TextButton(onPressed: () => setState(() => editingAddress = true),
                          child: const Text('Өзгерту')),
                    ])
                  else TextFormField(
                    controller: address,
                    autocorrect: false,
                    keyboardType: TextInputType.url,
                    textInputAction: TextInputAction.next,
                    style: const TextStyle(color: light),
                    decoration: const InputDecoration(
                        labelText: 'Сервер мекенжайы',
                        hintText: 'https://…/mobile_api.php'),
                    validator: (v) => RepairStore.serverAddress(v ?? '') == null
                        ? 'API мекенжайын енгізіңіз (HTTPS).'
                        : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: email,
                    autocorrect: false,
                    keyboardType: TextInputType.emailAddress,
                    textInputAction: TextInputAction.next,
                    style: const TextStyle(color: light),
                    decoration:
                        const InputDecoration(labelText: 'Электрондық пошта'),
                    validator: (v) => (v ?? '').contains('@')
                        ? null
                        : 'Пошта мекенжайын тексеріңіз.',
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: password,
                    obscureText: true,
                    enableSuggestions: false,
                    autocorrect: false,
                    style: const TextStyle(color: light),
                    decoration: const InputDecoration(labelText: 'Құпиясөз'),
                    validator: (v) =>
                        (v ?? '').isEmpty ? 'Құпиясөзді енгізіңіз.' : null,
                  ),
                  if (error != null)
                    Padding(
                        padding: const EdgeInsets.only(top: 10),
                        child: Text(error!,
                            style: const TextStyle(color: danger))),
                  const SizedBox(height: 16),
                  FilledButton(
                    style: FilledButton.styleFrom(
                        backgroundColor: const Color(0xFF2563EB),
                        foregroundColor: Colors.white),
                    onPressed: widget.store.busy ? null : login,
                    child: Text(widget.store.busy ? 'Кіруде…' : 'Кіру'),
                  ),
                  TextButton(
                    style: TextButton.styleFrom(foregroundColor: secondary),
                    onPressed: widget.store.busy
                        ? null
                        : () {
                            password.clear();
                            if (widget.openDemo != null) {
                              widget.openDemo!();
                            } else {
                              setState(() {
                                signing = false;
                                error = null;
                              });
                            }
                          },
                    child: Text(widget.openDemo == null
                        ? 'Бас тарту'
                        : 'Демо режимін ашу'),
                  ),
                ]),
          )),
    );
  }

  Future<void> logout() async {
    try {
      await widget.store.logout();
      if (mounted) feedback(context, 'Демо режим ашылды.');
    } catch (e) {
      if (mounted)
        feedback(
          context,
          'Құрылғыдағы сессия жабылды. Сервермен байланыс үзілді.',
        );
    }
  }

  @override
  Widget build(BuildContext context) => PageBody(
        children: [
          Text(widget.initialLogin ? 'Клиент кабинеті' : 'Профиль',
              style: headline),
          const SizedBox(height: 18),
          if (signing && !widget.store.online)
            signInForm(context)
          else ...[
            Container(
              decoration: panel,
              padding: const EdgeInsets.all(18),
              child: Row(
                children: [
                  const Mark(large: true),
                  const SizedBox(width: 14),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          widget.store.clientName ?? 'Демо клиент',
                          style: sectionTitle,
                        ),
                        Text(
                          widget.store.online
                              ? 'RepairPro клиенті'
                              : 'Жергілікті профиль',
                          style: meta,
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 23),
            Text(
              widget.store.online
                  ? 'Сервердегі өтінімдер'
                  : 'Өтінімдер қайда сақталады?',
              style: sectionTitle,
            ),
            const SizedBox(height: 6),
            Text(
              widget.store.online
                  ? 'Кабинетте өз аккаунтыңыздың өтінімдері көрсетіледі.'
                  : 'Демо өтінімдер осы құрылғыда сақталады. RepairPro серверіндегі өтінімдеріңізді көру үшін клиент кабинетіне кіріңіз.',
              style: meta,
            ),
            const SizedBox(height: 18),
            if (widget.store.online)
              OutlinedButton.icon(
                onPressed: widget.store.busy ? null : logout,
                icon: const Icon(Icons.logout),
                label: const Text('Кабинеттен шығу'),
              )
            else
              FilledButton.icon(
                onPressed: () => setState(() => signing = true),
                icon: const Icon(Icons.login),
                label: const Text('Клиент кабинетіне кіру'),
              ),
          ],
        ],
      );
}
