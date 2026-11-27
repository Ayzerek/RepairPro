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
  late final fromServer = widget.store.online;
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
          ? widget.store.requests.where((e) => e.id == widget.id).firstOrNull
          : null;
      return Scaffold(
        appBar: AppBar(title: const Text('Өтінім карточкасы')),
        body: r == null
            ? const PageBody(children: [EmptyList('Өтінім қолжетімсіз.')])
            : PageBody(
                children: [
                  Text(
                    r.number,
                    style: meta.copyWith(
                      fontWeight: FontWeight.w700,
                      letterSpacing: 1,
                    ),
                  ),
                  const SizedBox(height: 6),
                  Text(r.device, style: headline),
                  const SizedBox(height: 10),
                  Align(alignment: Alignment.centerLeft, child: StatusLabel(r)),
                  const SizedBox(height: 24),
                  const Text('Ақау сипаттамасы', style: sectionTitle),
                  const SizedBox(height: 9),
                  Text(
                    r.problem,
                    style: const TextStyle(
                      fontSize: 16,
                      height: 1.5,
                      color: ink,
                    ),
                  ),
                  const SizedBox(height: 23),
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
                              : '${r.price.toStringAsFixed(r.price == r.price.round() ? 0 : 2)} ₸',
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
                      'Сервис қабылдаған өтінімді клиент өзгерте алмайды.',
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
                style: const TextStyle(fontWeight: FontWeight.w600, color: ink),
              ),
            ],
          ),
        ),
      ],
    ),
  );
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
  late final server = widget.store.online;
  String? dateError;
  bool saving = false;
  @override
  void dispose() {
    device.dispose();
    problem.dispose();
    super.dispose();
  }

  Future<void> pick() async {
    final today = dayOf(DateTime.now());
    final initial = date == null || date!.isBefore(today)
        ? today
        : dayOf(date!);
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
        widget.existing == null ? 'Өтінім қосылды.' : 'Өзгерістер сақталды.',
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
          const SizedBox(height: 22),
          TextFormField(
            controller: device,
            validator: validateDevice,
            enabled: !saving,
            decoration: const InputDecoration(
              labelText: 'Құрылғы атауы',
              hintText: 'Мысалы, Lenovo IdeaPad 5',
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
                  prefixIcon: const Icon(Icons.calendar_today_outlined),
                  errorText: dateError,
                ),
                child: Text(
                  date == null ? 'Күнді таңдаңыз' : displayDate(date!),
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
        ],
      ),
    ),
  );
}

class ProfileScreen extends StatefulWidget {
  const ProfileScreen(this.store, {super.key});
  final RepairStore store;
  @override
  State<ProfileScreen> createState() => _ProfileState();
}

class _ProfileState extends State<ProfileScreen> {
  final form = GlobalKey<FormState>();
  final address = TextEditingController(
    text: const String.fromEnvironment('REPAIRPRO_API'),
  );
  final email = TextEditingController(), password = TextEditingController();
  bool signing = false;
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
      password.clear();
      if (mounted) {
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
      const Text('Профиль', style: headline),
      const SizedBox(height: 18),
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
      else if (!signing)
        FilledButton.icon(
          onPressed: () => setState(() => signing = true),
          icon: const Icon(Icons.login),
          label: const Text('Клиент кабинетіне кіру'),
        )
      else
        Form(
          key: form,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              TextFormField(
                controller: address,
                autocorrect: false,
                keyboardType: TextInputType.url,
                decoration: const InputDecoration(
                  labelText: 'Сервер мекенжайы',
                  hintText: 'https://…/mobile_api.php',
                ),
                validator: (v) => RepairStore.serverAddress(v ?? '') == null
                    ? 'API мекенжайын енгізіңіз (HTTPS).'
                    : null,
              ),
              const SizedBox(height: 12),
              TextFormField(
                controller: email,
                autocorrect: false,
                keyboardType: TextInputType.emailAddress,
                decoration: const InputDecoration(
                  labelText: 'Электрондық пошта',
                ),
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
                decoration: const InputDecoration(labelText: 'Құпиясөз'),
                validator: (v) =>
                    (v ?? '').isEmpty ? 'Құпиясөзді енгізіңіз.' : null,
              ),
              if (error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 10),
                  child: Text(
                    error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                ),
              const SizedBox(height: 16),
              FilledButton(
                onPressed: widget.store.busy ? null : login,
                child: Text(widget.store.busy ? 'Кіруде…' : 'Кіру'),
              ),
              TextButton(
                onPressed: widget.store.busy
                    ? null
                    : () {
                        password.clear();
                        setState(() {
                          signing = false;
                          error = null;
                        });
                      },
                child: const Text('Бас тарту'),
              ),
            ],
          ),
        ),
    ],
  );
}
