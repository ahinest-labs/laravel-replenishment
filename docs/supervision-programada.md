# Supervisión de inventario y propuestas manuales

## Operación desde 7.5-A

En **Configuración → Supervisión programada**, cree, filtre o edite calendarios independientes. Nacen pausados. **Archivar** conserva las versiones y ejecuciones y retira la programación del listado predeterminado. El filtro **Archivada** permite consultar esos registros. La sesión web requiere `replenishment.supervision_view` para consultar, y además `replenishment.supervision_manage` para administrar o `replenishment.supervision_run` para ejecutar manualmente. Asigne los permisos expresamente.

La migración propia `2026_11_26_000012_create_supervision` utiliza `PersistenceConnection` y admite las dos modalidades de instalación existentes. Las tablas son:

| Tabla | Responsabilidad |
|---|---|
| `replenishment_schedules` | Estado actual, creador, versión y siguiente vencimiento |
| `replenishment_schedule_versions` | Fotografía inmutable, actor y fecha de cada alta, edición, pausa, activación o archivo |
| `replenishment_supervision_runs` | Ocurrencia, versión, origen y operador, tiempos, entregas, intentos, errores, conteos y resultados |

Cada versión conserva los destinatarios, el alcance, las hipótesis y la identidad del responsable. Las exclusiones opcionales forman parte de esa misma versión. El Evento 1 requiere un proveedor del maestro con un vínculo activo y una política activa.

### Exclusiones de productos

En los tres eventos, una coincidencia con **cualquiera** de las reglas excluye el producto completo, incluida una selección explícita. Las reglas se evalúan dentro del ámbito comercial de la programación. Puede usar hasta 20 reglas, con textos de hasta 200 caracteres. Para `IN`, indique de 1 a 100 valores, uno por línea. La API recibe un arreglo de cadenas en `values`. Los demás operadores reciben una cadena en `value`.

Código (`producto`) y descripción (`descripcio`) admiten `=`, `IN` y `LIKE`. En `LIKE`, `%` representa cero o más caracteres y `_` representa exactamente uno. El resto es literal, incluidos corchetes y barras. Se compara el texto completo en minúsculas Unicode, con acentos significativos, sin normalización de equivalencias Unicode ni conversión de códigos a números. El adaptador elimina el relleno final del maestro. Las comparaciones se hacen en el paquete, con independencia de la colación de las bases.

`REPLENISHMENT_SUPERVISION_ALLOW_PRODUCT_COMPARISON=false` es el valor predeterminado. Con `true` se habilitan `>` y `<` para códigos en orden lexicográfico UTF-8. Por ejemplo, `10` precede a `2` y `001` sigue siendo distinto de `1`. Desactivar la opción conserva las comparaciones congeladas y permite retirarlas. Una edición crea una versión nueva. Omitir `exclusions` conserva las reglas de la versión editada y enviar `[]` las elimina de la nueva versión.

El adaptador `product_descriptions` lee el maestro por bloques de hasta diez códigos cuando hay reglas. Una lectura indispensable incompleta pasa por la recuperación habitual. La ejecución conserva su versión y confirma el resultado de cada producto junto al cursor. La vista **Productos excluidos** permite consultar las reglas coincidentes y la descripción observada, así como exclusiones comerciales anteriores con el motivo registrado.


**Calendario.** La hora corresponde a la zona elegida, por defecto `America/Caracas`. Inicio y vencimiento son fechas civiles inclusivas. Lunes es el día semanal 1. Los meses que carecen del día solicitado y las horas inexistentes al adelantar el reloj se omiten. Una hora repetida da lugar a una sola ocurrencia. Los instantes de ejecución se guardan en segundos UTC y la duración medida en milisegundos.

Después de una parada se reserva una ocurrencia atrasada y se avanza al siguiente instante futuro. Si ya terminó la vigencia, se descarta el vencimiento. Las modificaciones recalculan el calendario. Cada ejecución reservada mantiene su versión anterior. **Ejecutar ahora** admite programaciones pausadas y mantiene la próxima fecha. Un mismo UUID manual devuelve el mismo registro.

### Puesta en marcha en consult-web

1. Instale la migración al desplegar, mediante la modalidad ya utilizada. Para el historial dedicado, el comando es `php artisan replenishment:migrate`. Registre y asigne los permisos.
2. Configure una conexión de cola asíncrona existente, por ejemplo `REPLENISHMENT_QUEUE_CONNECTION=database`, y actualice la caché de configuración si corresponde. La tabla técnica `jobs` pertenece al consumidor y debe estar preparada en el transporte, separado del ERP. También se admiten Redis, Beanstalkd y SQS. Si se omite la variable, se usa `queue.default`; un transporte síncrono genera un error de despacho.
3. Desde el directorio del consumidor, programe **cada minuto** el primer comando y mantenga el segundo bajo un gestor de procesos:

   ```sh
   php artisan schedule:run
   php artisan queue:work database --queue=replenishment --tries=1 --timeout=60
   ```

   En Windows, configure el Programador de tareas con el ejecutable PHP, el argumento `artisan schedule:run` y el directorio de inicio de `consult-web`. Sustituya `database` en el worker por la conexión elegida. Configure `retry_after` o la visibilidad del transporte por encima del timeout del job. En plataformas sin PCNTL, el gestor de procesos debe poder terminar un worker atascado. El Kernel registra `replenishment:supervise` cada minuto.

### Reservas y límites actuales

El Scheduler confirma la reserva antes de enviar el mensaje. La ocurrencia programada es única por calendario e instante. El worker confirma el inicio, analiza fuera de la transacción y comprueba estado, token y vencimiento antes de publicar. Una entrega pendiente se puede renovar tras 15 minutos hasta un máximo de tres envíos. Cada renovación invalida el token anterior. La causa de los fallos se conserva aunque una entrega posterior tenga éxito.

Una reserva de trabajo vence a los tres minutos. La recuperación conserva la auditoría. Los ejecutores de un solo paso interrumpidos quedan fallidos. Los eventos de reposición y presentación pueden retomar un bloque pendiente con un nuevo token.

El Scheduler conserva la primera ocurrencia sin detector y omite las siguientes de esa versión hasta que exista un ejecutor.

## Evento 1 · Necesidades de reposición

`consult-web` registra `replenishment_needed` para su ubicación ERP configurada. La migración propia `000013` añade el cursor a la ejecución y la tabla `replenishment_supervision_products`, con un resultado inmutable por ejecución y código. Al desplegar, aplique la migración con la modalidad de instalación existente y reinicie los trabajadores de cola.

El calendario y «Ejecutar ahora» usan el mismo detector. El formulario comparte con la generación manual el directorio de proveedores, las políticas activas y el selector de presentaciones comprables. «Todos los elegibles» resuelve los vínculos activos con una única presentación válida al comenzar cada ejecución. En «Selección específica» se conservan los códigos exactos elegidos por página o filtro. Cambiar de proveedor limpia la selección. Las selecciones de edición caducan tras dos horas y admiten hasta 10.000 productos. Antes de analizar cada código se verifica de nuevo su elegibilidad. Una baja queda registrada como exclusión, con su motivo.

El planificador consulta inventario, reservas, pendientes y plazos con los adaptadores de lectura. Antes de planificar cada producto, supervisión solicita una actualización comercial desde el ERP para el intervalo que termina al inicio del día operativo fijado. La publicación y su referencia en la ejecución se confirman juntas. El cálculo y sus reintentos usan ese `sales_run_id`. Con la fuente heredada se conserva la métrica y la huella de la caché actualizada. Un corte que excluya todo el intervalo queda identificado como `outside_cutoff`. La falta de historia suficiente se conserva en la evidencia. Las programaciones nuevas permiten por defecto la heurística histórica y la simulación de cero entradas desconocidas, con seguridad manual explícita de cero. El cero sirve para cualquier unidad. Una seguridad positiva exige un único producto y su unidad base verificada. Se conservan las opciones y la procedencia de las entradas en la evidencia. Las versiones previas mantienen sus hipótesis. Si les falta proveedor o política, el responsable debe seleccionarlos antes de iniciar un nuevo análisis.

Cada observación distingue existencia física agotada, disponible inferior al mínimo, disponible igual o inferior al punto de pedido y compra proyectada. Se comparan decimales exactos y umbrales en la unidad verificada. Para la proyección se conserva la necesidad del motor o, cuando falta seguridad, el déficit que el motor ya proyecta sin compra. Este último puede indicar necesidad sin cuantificar una compra. Las cantidades sugeridas proceden exclusivamente del redondeo del planificador. Una señal positiva puede coexistir con otras desconocidas.

El resultado y el cursor se confirman juntos. Una interrupción sólo permite repetir el producto pendiente, hasta tres entregas por paso. Los totales se publican al alcanzar el final. El historial presenta las alertas comprobadas, con «cantidad por determinar» si falta la cantidad sugerida. Se consultan aparte los diagnósticos y el conjunto completo, en páginas de diez productos. Las ejecuciones abiertas muestran conteos parciales. La evidencia original puede copiarse íntegra en JSON. El día y la zona del planificador quedan fijados al iniciar el trabajo. Si cambia el día o la zona durante una entrega, la ejecución se detiene con causa explícita y conserva los productos ya confirmados. Una ejecución anterior al ajuste que ya había comenzado sin fijar el día requiere una nueva solicitud. Un producto especialmente lento aún puede agotar el tiempo del worker. El detector se limita al análisis. El envío posterior utiliza la cola de correo.

## Evento 2 · Productos vinculados sin presentación válida

`missing_presentation` revisa la configuración comercial propia. Elija todos los proveedores vinculados o agregue varios mediante el buscador. La selección específica permite buscar códigos y marcarlos entre páginas, incluidos los que todavía carecen de presentación. Este evento sólo necesita el alcance y el calendario habituales.

Cada entrega examina un producto con vínculos activos dentro del límite de vínculos fijado al iniciar. La última revisión por unidad determina la vigencia. La regla de compra del paquete decide si existe una única presentación válida. Una incidencia en cualquier proveedor sitúa el producto en **Sin presentación válida**. El informe conserva las revisiones observadas, los valores originales, las unidades y los motivos por proveedor. **Todos los productos** incluye también los configurados correctamente. El detalle permite copiar la evidencia en JSON. Las descripciones se consultan por página al visualizar el informe y pueden haber cambiado desde la ejecución.

## Evento 3 · Proveedores identificados sin vínculo activo

El selector busca por código o descripción en el maestro de productos, incluidos los productos sin vínculos. «Todos los productos del ERP» recorre el catálogo mediante paginación por clave `producto`, en bloques de hasta 200 registros, sin `HOLDLOCK` ni transacciones prolongadas. Al iniciar el recorrido se fija la clave máxima observada como límite superior. Esto evita incorporar productos posteriores con códigos mayores, aunque no constituye una instantánea transaccional frente a inserciones concurrentes con códigos intermedios. Los códigos recopilados se conservan para la ejecución y el siguiente análisis vuelve a consultar el catálogo.

En OrbisNET se observa `I00001.provecompr`. Para la historia se contrastan líneas positivas de `C02091` con el encabezado único de `C02092` por documento y número, fecha y proveedor. Las recepciones positivas ENT de `I00017` requieren encabezado único compatible en `I00018` y definición documental en `I00055`. Cuando el encabezado indica una orden, se verifica la referencia con el producto, el proveedor y la fecha de la orden. Una recepción documentada sin referencia identifica a su proveedor por su propio encabezado. Se verifica cada auxiliar en `C01004` como proveedor tipo P. Cada versión del Evento 3 permite elegir entre 6 y 12 meses de compras. Las versiones anteriores sin ese campo utilizan 6 meses. El intervalo empieza al restar esos meses al día operativo congelado (si ese día no existe en el mes inicial, se usa su último día) y termina al concluir el día operativo. Cada producto conserva los meses y los límites utilizados en su evidencia. El proveedor actual del maestro se consulta siempre. Una orden anterior al intervalo puede verificar la referencia de una recepción del período, sin contarse como compra del período.

Se leen hasta diez productos por bloque y hasta doscientas líneas por consulta documental. Cada confirmación conserva el resultado individual, el cursor y la evidencia pendiente del bloque. Un fallo de origen conserva lo confirmado y queda sujeto a la recuperación habitual. El catálogo queda fijo; la evidencia comercial se observa al leer cada bloque y los vínculos se contrastan por producto.

El informe agrupa las parejas inexistentes o inactivas por producto. El origen histórico identifica candidatos para revisión comercial. Las identidades dudosas quedan en diagnósticos, incluso dentro de una alerta que tiene otra pareja comprobada. «Todos los productos» y la evidencia JSON conservan también los casos correctamente vinculados. El tamaño y el tiempo de lectura dependen del catálogo y de los documentos realmente existentes.

## Entrega 7.4.2-A

El comprador elige un proveedor vinculado, verifica su identidad y selecciona expresamente una política. La generación congela la selección y conserva la política, las hipótesis, los resultados y las decisiones de esa ejecución. Una nueva configuración se aplica a operaciones posteriores. La propuesta sigue requiriendo revisión y guardado explícitos.

En consult-web, el selector parte de las relaciones activas de `ProductSupplier` en la conexión propia. Busca un fragmento literal de código o razón social, devuelve hasta veinte proveedores por página y obtiene nombres del maestro en lotes de hasta cien códigos. Cada petición revisa como máximo quinientos códigos. Una búsqueda poco frecuente puede requerir continuar a la página siguiente incluso si el bloque actual carece de coincidencias. Los conteos agrupados se consultan para la página visible. No hay una instantánea distribuida de ambos motores.

Cada proveedor muestra productos vinculados, productos con una sola presentación vigente, pendientes sin presentación y, cuando corresponde, productos con varias opciones. Sólo cuenta la última revisión activa por relación y unidad de compra activa. La identidad sin nombre sigue visible. Los contadores del proveedor describen su configuración. Desde 7.4.2-A.1, la tabla de generación y la congelación exigen una relación activa y una sola presentación comercial vigente e íntegra. El factor y el múltiplo deben ser positivos y el mínimo no negativo. Los productos con varias presentaciones quedan pendientes de resolución; la elección del comprador al editar una decisión posterior sigue disponible. La verificación exacta también permite introducir un código directamente.

La política reúne los parámetros generales, el horizonte, la estrategia, los escenarios y las opciones avanzadas. El comprador puede alternar estrategias antes de guardar conservando la ventana y los bloques de la edición abierta. Los pesos aplicables deben sumar 100 %. La continuidad asumida requiere consentimiento expreso. El nivel de servicio es un objetivo comercial.

En la generación, el comprador autoriza por separado la estimación histórica exploratoria y la hipótesis de cero entradas desconocidas. Puede dejar desconocida la seguridad, fijarla en cero o introducir unidades adicionales. El presupuesto sirve para revisar importes. La preparación estadística mantiene las tres modalidades de D2. El detalle diferencia el consumo durante el plazo, durante la cobertura posterior y durante toda la protección.

Las cantidades del resumen se presentan con coma y hasta dos decimales, y las tasas comparativas con hasta cuatro. Una magnitud muy pequeña conserva una indicación de su signo. Los factores y las cantidades editables conservan todas las cifras significativas. Los importes mantienen su moneda declarada, los porcentajes su escala y los valores desconocidos su condición. La evidencia técnica conserva el valor de origen.

## Informes de correo e historial

La migración propia `000014` añade la decisión `mail_requested` a cada ejecución y crea `replenishment_supervision_notices`, con una fila única por ejecución y destinatario. Al desplegar, aplique la migración pendiente con la modalidad habitual de la instalación y reinicie los trabajadores. Las ejecuciones previas conservan el historial sin solicitar envíos retrospectivos.

Las programaciones solicitan correo automáticamente. **Ejecutar ahora** muestra los destinatarios de la versión consultada y requiere confirmación. Su casilla de correo empieza desmarcada. La primera solicitud con un UUID fija la decisión. El cierre correcto confirma conjuntamente los conteos y las solicitudes de correo de la versión congelada, incluso cuando no hay incidencias. Un cierre fallido no crea envíos.

El comando periódico existente recoge las notificaciones pendientes en su siguiente pasada. Mantenga activo el trabajador de análisis y ejecute otro proceso para la cola de correo, usando la misma conexión asíncrona configurada para la supervisión:

```shell
php artisan queue:work --queue=replenishment-mail --timeout=120 --tries=1
```

Si la conexión de supervisión difiere de la predeterminada, añada su nombre después de `queue:work`. Configure `retry_after` o la visibilidad del transporte por encima de 120 segundos. El consumidor aporta `APP_URL` con su URL pública y el mailer SMTP habitual, sin redirección global de destinatarios. Se envía un mensaje individual a cada dirección congelada.

La bandeja registra `pending` (pendiente de entrega), `sending` (reserva en preparación o transmisión), `sent` (aceptación por el transporte), `failed` (intentos previos agotados o mensaje explícitamente declinado) y `uncertain` (transmisión iniciada sin confirmación). El historial muestra el destinatario, estado, intentos, aceptación y último error público. Se admiten hasta tres reservas previas al envío. Una reserva de cola caduca a los 15 minutos y una de preparación o transmisión a los cinco. La conciliación de un resultado incierto requiere consultar el transporte; no hay reenvío automático. La aceptación no acredita la entrega a la bandeja del destinatario.

El HTML lista hasta `replenishment.supervision_mail_product_limit` productos (30 por defecto), por primer proveedor afectado y código textual. El mensaje reduce el detalle cuando es largo e indica los productos adicionales. El enlace abre la ejecución completa, protegida por sesión y permiso de consulta. El informe web admite filtros literales por código, descripción y proveedor, combinables con la clasificación y la página. La búsqueda textual examina resultados por bloques en el servidor. Las nuevas observaciones guardan los rótulos disponibles; la consulta web puede completar nombres antiguos mediante el directorio actual. El correo utiliza exclusivamente datos persistidos y muestra los desconocidos como tales.

En el Evento 1, gris identifica agotamiento físico, amarillo demanda descendente y verde demanda creciente. La prioridad es agotamiento, descenso, crecimiento y estado normal. Las etiquetas conservan señales simultáneas. El motor actual documenta la tendencia histórica; un pronóstico utilizable por sí solo no acredita un aumento futuro. El informe conserva la cantidad sugerida del planificador o indica «cantidad por determinar». Los otros eventos muestran causas comerciales sin colores de tendencia.

## Parámetros del maestro de inventario

Antes de incorporar `I00001.minimo`, `maximo`, `diasmin`, `diasmax`, `diasptoped` y `ptopedido` habrá que verificar significado, unidad, ámbito, vigencia y tratamiento de nulos con el responsable del ERP. Se propone un contrato de lectura específico para los parámetros por producto y destino, con un adaptador OrbisNET en el consumidor. `ProductSource` seguirá resolviendo identidades y el contrato de inventario seguirá suministrando saldos. La conexión de persistencia del paquete conservará su independencia.

En una entrega posterior, la revisión podrá comparar el valor leído con una sugerencia y registrar si el responsable conserva, acepta o personaliza el valor. Una eventual escritura requerirá un contrato de actualización separado, permiso específico, comprobación de la versión del maestro y auditoría de valores anterior y nuevo. Antes de definir fórmulas habrá que distinguir mínimos, máximos, punto de pedido y protección ya contabilizada. El máximo no acredita stock de seguridad.

Esta entrega comprende interfaz y lecturas de proveedores. Las condiciones de escritura autorizada del maestro se documentan en su integración específica.
